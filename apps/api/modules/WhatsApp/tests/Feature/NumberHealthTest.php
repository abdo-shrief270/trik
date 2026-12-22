<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\DailyBroadcastLimit;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\RefreshNumberHealth;
use Modules\WhatsApp\Application\NumberAlerts;
use Modules\WhatsApp\Application\NumberHealth;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\NumberInfo;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\NumberAlert;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Notifications\NumberAlertNotice;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Domain\WorkspaceRole;

/* Number health (#54): quality, tier, throughput, name and account status; the hourly check, Meta's webhooks, alerts. */

beforeEach(function (): void {
    Notification::fake();
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->owner = ownerWithWorkspace('Nour Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-H1', ['api_key' => 'k'], 'WABA-H'));
});

function healthOf(string $numberId, array $headers): array
{
    return inboxAs($headers)->getJson("/v1/whatsapp/numbers/{$numberId}/health")->assertOk()->json('data');
}

it('reads the number\'s health when it connects and shows it on the panel', function (): void {
    $h = healthOf($this->number->id, $this->owner['headers']);
    expect($h)->toMatchArray(['quality_rating' => 'GREEN', 'messaging_tier' => 'TIER_UNLIMITED', 'throughput_level' => 'STANDARD', 'name_status' => 'APPROVED', 'account_status' => 'CONNECTED', 'messages_per_second' => 80, 'test' => false])
        ->and($h['tier_usage'])->toBe(['tier' => 'TIER_UNLIMITED', 'limit' => null, 'used' => 0, 'share' => null])
        ->and($h['alerts'])->toBe([]);
    // a tier Meta reports sets the limit
    inWs($this->ws, fn () => $this->number->forceFill(['messaging_tier' => 'TIER_1K'])->save());
    expect(healthOf($this->number->id, $this->owner['headers'])['tier_usage'])->toBe(['tier' => 'TIER_1K', 'limit' => 1000, 'used' => 0, 'share' => 0]);
    // the list carries it too
    inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/numbers')->assertJsonPath('data.0.health.messaging_tier', 'TIER_1K')->assertJsonPath('data.0.recent_alerts', 0);
});

it('queues a refresh for every connected number, in its workspace, from the hourly command', function (): void {
    // the command reads every shard on its owner connection: its fixtures are committed there (the test's transaction is invisible to it)
    $o = DB::connection('owner');
    $ids = ['org' => (string) Str::uuid7(), 'ws' => (string) Str::uuid7(), 'live' => (string) Str::uuid7(), 'test' => (string) Str::uuid7()];
    $o->table('workspaces_organizations')->insert(['id' => $ids['org'], 'name' => 'Health', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('workspaces')->insert(['id' => $ids['ws'], 'organization_id' => $ids['org'], 'name' => 'Health', 'slug' => 'health-'.$ids['ws'], 'created_at' => now(), 'updated_at' => now()]);
    $o->table('whatsapp_numbers')->insert([
        ['id' => $ids['live'], 'workspace_id' => $ids['ws'], 'provider' => 'fake', 'external_id' => 'health-'.$ids['live'], 'credentials' => encrypt([]), 'is_test' => false, 'created_at' => now(), 'updated_at' => now()],
        ['id' => $ids['test'], 'workspace_id' => $ids['ws'], 'provider' => 'lab', 'external_id' => 'health-'.$ids['test'], 'credentials' => encrypt([]), 'is_test' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    try {
        Queue::fake([RefreshNumberHealth::class]);
        $this->artisan('whatsapp:health')->assertSuccessful();
        Queue::assertPushed(RefreshNumberHealth::class, fn (RefreshNumberHealth $job, ?string $queue, mixed $payload = null): bool => $job->numberId === $ids['live']);
        Queue::assertNotPushed(RefreshNumberHealth::class, fn (RefreshNumberHealth $job): bool => $job->numberId === $ids['test']);
    } finally {
        $o->table('workspaces')->where('id', $ids['ws'])->delete(); // cascades
        $o->table('workspaces_organizations')->where('id', $ids['org'])->delete();
    }
});

it('alerts the owners (email, in the app, live) when a refresh finds the quality dropped', function (): void {
    app(FakeWhatsApp::class)->numberInfo = new NumberInfo('+20 100 000 0000', 'Trik Test Store', 'YELLOW', 'TIER_1K', 'STANDARD', 'APPROVED', 'CONNECTED');
    inWs($this->ws, fn () => (new RefreshNumberHealth($this->number->id))->handle(app(NumberHealth::class)));

    $h = healthOf($this->number->id, $this->owner['headers']);
    expect($h['quality_rating'])->toBe('YELLOW')->and($h['alerts'][0])->toMatchArray(['kind' => 'quality_dropped', 'data' => ['from' => 'GREEN', 'to' => 'YELLOW']]);
    Notification::assertSentOnDemand(NumberAlertNotice::class, fn (NumberAlertNotice $n, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === $this->owner['user']->email && $n->kind === 'quality_dropped');
    expect(collect($this->realtime->sent)->firstWhere('data.type', 'whatsapp.number_alert'))->toMatchArray(['channel' => 'inbox:'.$this->ws]);

    // no new drop, no new alert
    inWs($this->ws, fn () => (new RefreshNumberHealth($this->number->id))->handle(app(NumberHealth::class)));
    expect(inWs($this->ws, fn () => NumberAlert::query()->count()))->toBe(1);
});

it('asks the provider for the health outside any database transaction (refresh, the hourly job, connecting)', function (): void {
    $baseline = inWs($this->ws, fn (): int => DB::transactionLevel());
    $levels = [];
    app(FakeWhatsApp::class)->whileAskingNumberInfo = function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    };

    $this->travel(2)->minutes();
    inboxAs($this->owner['headers'])->postJson("/v1/whatsapp/numbers/{$this->number->id}/health")->assertOk();
    inWs($this->ws, fn () => (new RefreshNumberHealth($this->number->id))->handle(app(NumberHealth::class)));
    inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-H2', ['api_key' => 'k'], 'WABA-H'));

    expect($levels)->toHaveCount(3)
        ->and(array_values(array_unique($levels)))->toBe([$baseline]);
});

it('records a provider error on the panel instead of failing', function (): void {
    app(FakeWhatsApp::class)->numberInfoFailure = new ProviderRequestFailed('down', true, 503);
    $this->travel(2)->minutes();
    $h = inboxAs($this->owner['headers'])->postJson("/v1/whatsapp/numbers/{$this->number->id}/health")->assertOk()->json('data');
    expect($h['error'])->toBe('down')->and($h['quality_rating'])->toBe('GREEN');
    inboxAs($this->owner['headers'])->postJson("/v1/whatsapp/numbers/{$this->number->id}/health")->assertStatus(429)->assertJsonPath('code', 'rate-limited');
});

it('follows Meta\'s quality, tier and account webhooks, routed by the WABA', function (): void {
    config(['whatsapp.providers.meta_cloud.app_secret' => 'meta-app-secret']);
    $meta = inWs($this->ws, fn (): WhatsAppNumber => tap((new WhatsAppNumber)->forceFill([
        'provider' => 'meta_cloud', 'external_id' => '1061001', 'waba_id' => '2072002', 'display_phone_number' => '+20 100 111 2222',
        'credentials' => ['access_token' => 't'], 'status' => 'active', 'messaging_tier' => 'TIER_1K', 'quality_rating' => 'GREEN',
    ]))->save());
    $post = function (array $change): void {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2072002', 'time' => time(), 'changes' => [$change]]]], JSON_THROW_ON_ERROR);
        $this->call('POST', '/webhooks/whatsapp/meta_cloud', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
    };

    $post(['field' => 'phone_number_quality_update', 'value' => ['display_phone_number' => '201001112222', 'event' => 'UPGRADE', 'current_limit' => 'TIER_10K']]);
    expect(inWs($this->ws, fn () => $meta->fresh()->messaging_tier))->toBe('TIER_10K');
    // the broadcast cap follows the stored tier (#554)
    expect(inWs($this->ws, fn () => app(DailyBroadcastLimit::class)->tierLimit($meta->id)))->toBe(10_000);

    $post(['field' => 'phone_number_quality_update', 'value' => ['display_phone_number' => '201001112222', 'event' => 'FLAGGED', 'current_limit' => 'TIER_10K']]);
    $post(['field' => 'account_update', 'value' => ['phone_number' => '201001112222', 'event' => 'ACCOUNT_RESTRICTION', 'restriction_info' => [['restriction_type' => 'RESTRICTED_ADD_PHONE_NUMBER_ACTION']]]]);
    $h = healthOf($meta->id, $this->owner['headers']);
    expect($h['quality_rating'])->toBe('RED')->and($h['account_status'])->toBe('RESTRICTED')
        ->and($h['policy_flags'])->toContain('ACCOUNT_RESTRICTION')
        ->and(array_column($h['alerts'], 'kind'))->toEqualCanonicalizing(['quality_dropped', 'number_restricted']);
    // the other number (another WABA) is untouched
    expect(healthOf($this->number->id, $this->owner['headers'])['quality_rating'])->toBe('GREEN');
});

it('uses the stored tier for the daily broadcast cap, unless config overrides it', function (): void {
    inWs($this->ws, fn () => $this->number->forceFill(['messaging_tier' => 'TIER_250'])->save());
    expect(inWs($this->ws, fn () => app(DailyBroadcastLimit::class)->of($this->ws, $this->number->id)))->toMatchArray(['limit' => 250, 'source' => 'meta_tier']);
    config(['whatsapp.tier_limits' => [$this->number->id => 100]]);
    expect(inWs($this->ws, fn () => app(DailyBroadcastLimit::class)->tierLimit($this->number->id)))->toBe(100);
    inWs($this->ws, fn () => $this->number->forceFill(['messaging_tier' => 'TIER_UNLIMITED'])->save());
    config(['whatsapp.tier_limits' => []]);
    expect(inWs($this->ws, fn () => app(DailyBroadcastLimit::class)->tierLimit($this->number->id)))->toBeNull();
});

it('warns once when a broadcast takes the number past 80% of its tier', function (): void {
    Queue::fake();
    inWs($this->ws, fn () => $this->number->forceFill(['messaging_tier' => 'TIER_50'])->save());
    $send = fn (int $from, int $count) => inWs($this->ws, fn () => app(SendBroadcast::class)->handle($this->number, (string) Str::uuid7(), new TemplateMessage('summer_sale', 'ar'),
        array_map(fn (int $i) => PhoneNumber::fromString('20100000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT)), range($from, $from + $count - 1))));

    $send(1, 30);
    expect(inWs($this->ws, fn () => NumberAlert::query()->count()))->toBe(0);
    cache()->forget('whatsapp-tier-check:'.$this->number->id);
    $send(31, 11);
    expect(inWs($this->ws, fn () => NumberAlert::query()->pluck('kind')->all()))->toBe(['tier_limit_near']);
    cache()->forget('whatsapp-tier-check:'.$this->number->id);
    $send(42, 5);
    expect(inWs($this->ws, fn () => NumberAlert::query()->count()))->toBe(1); // once a day
    expect(healthOf($this->number->id, $this->owner['headers'])['tier_usage'])->toMatchArray(['limit' => 50, 'used' => 46]);
});

it('keeps health inside the workspace, and refreshing needs whatsapp.numbers.manage', function (): void {
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson("/v1/whatsapp/numbers/{$this->number->id}/health")->assertNotFound();
    inboxAs($other['headers'])->postJson("/v1/whatsapp/numbers/{$this->number->id}/health")->assertNotFound();

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson("/v1/whatsapp/numbers/{$this->number->id}/health")->assertOk();
    inboxAs($agent['headers'])->postJson("/v1/whatsapp/numbers/{$this->number->id}/health")->assertForbidden();
    expect(inWs($this->ws, fn () => DB::table('whatsapp_number_alerts')->count()))->toBe(0);
});

it('lets each member dismiss an alert for themselves, stored on the server', function (): void {
    $alert = inWs($this->ws, fn () => app(NumberAlerts::class)->raise($this->number, 'quality_dropped', ['from' => 'GREEN', 'to' => 'YELLOW']));
    $second = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-H3', ['api_key' => 'k'], 'WABA-H'));
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $other = ownerWithWorkspace('Other');
    $dismiss = fn (array $who, string $number, string $id) => inboxAs($who['headers'])->postJson("/v1/whatsapp/numbers/{$number}/alerts/{$id}/dismiss");

    // another workspace, another number, a made-up id: not found, nothing stored
    $dismiss($other, $this->number->id, $alert->id)->assertNotFound();
    $dismiss($this->owner, $second->id, $alert->id)->assertNotFound()->assertJsonPath('code', 'alert-not-found');
    $dismiss($this->owner, $this->number->id, (string) Str::uuid7())->assertNotFound();
    expect(inWs($this->ws, fn () => DB::table('whatsapp_number_alert_dismissals')->count()))->toBe(0);

    $dismiss($this->owner, $this->number->id, $alert->id)->assertNoContent();
    $dismiss($this->owner, $this->number->id, $alert->id)->assertNoContent(); // twice is once

    expect(healthOf($this->number->id, $this->owner['headers'])['alerts'][0])->toMatchArray(['id' => $alert->id, 'dismissed' => true])
        ->and(healthOf($this->number->id, $agent['headers'])['alerts'][0])->toMatchArray(['id' => $alert->id, 'dismissed' => false]);
    // by id: both numbers may share a created_at, so their order in the list isn't fixed
    $recent = fn (array $who): int => (int) collect(inboxAs($who['headers'])->getJson('/v1/whatsapp/numbers')->assertOk()->json('data'))
        ->firstWhere('id', $this->number->id)['recent_alerts'];
    expect($recent($this->owner))->toBe(0)->and($recent($agent))->toBe(1);

    // an agent (numbers.view) may dismiss for themselves too
    $dismiss($agent, $this->number->id, $alert->id)->assertNoContent();
    expect(inWs($this->ws, fn () => DB::table('whatsapp_number_alert_dismissals')->count()))->toBe(2);
});
