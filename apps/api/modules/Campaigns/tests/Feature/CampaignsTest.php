<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveWorkspace;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Campaigns\Application\CampaignTick;
use Modules\Campaigns\Application\StartCampaign;
use Modules\Campaigns\Domain\StartOutcome;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\LabNumbers;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Modules\Workspaces\Domain\WorkspaceRole;

/** A connected Fake number with approved marketing, utility and authentication templates. */
function campaignNumber(string $ws, string $pnid = 'PNID-C1'): WhatsAppNumber
{
    $fake = app(FakeWhatsApp::class);
    $fake->templates['summer_sale'] = new Template('summer_sale', 'ar', 'APPROVED', 'MARKETING', [['type' => 'BODY', 'text' => 'Sale!']]);
    $fake->templates['order_update'] = new Template('order_update', 'ar', 'APPROVED', 'UTILITY', [['type' => 'BODY', 'text' => 'Your order']]);
    $fake->templates['login_code'] = new Template('login_code', 'ar', 'APPROVED', 'AUTHENTICATION', [['type' => 'BODY', 'text' => '{{1}}']]);
    $fake->templates['draft_promo'] = new Template('draft_promo', 'ar', 'PENDING', 'MARKETING', [['type' => 'BODY', 'text' => 'Soon']]);

    return inWs($ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, $pnid, ['api_key' => 'k']));
}

/** Marketing opt-ins for `$count` numbers (201200000001…). @return list<string> */
function campaignOptIns(string $ws, int $count, int $from = 1): array
{
    $phones = array_map(fn (int $i): string => (string) (201200000000 + $i), range($from, $from + $count - 1));
    inWs($ws, fn () => app(ContactConsents::class)->grantPhones($phones, ConsentPurpose::Marketing, ConsentSource::CsvImport, null, true));

    return $phones;
}

function campaignCreate(array $headers, string $numberId, string $template = 'summer_sale', array $extra = []): TestResponse
{
    return inboxAs($headers)->postJson('/v1/campaigns', ['name' => 'Winter sale', 'number_id' => $numberId, 'template' => ['name' => $template, 'language' => 'ar'], ...$extra]);
}

function campaignSend(array $headers, string $id, array $body = [], ?string $key = null): TestResponse
{
    return inboxAs($headers)->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())->postJson("/v1/campaigns/{$id}/send", $body);
}

/** @param list<array{0: string, 1: string}> $statuses provider message id, status */
function campaignStatuses(string $pnid, array $statuses): array
{
    return CloudApi::wrap($pnid, ['statuses' => array_map(fn (array $s): array => array_filter([
        'id' => $s[0], 'status' => $s[1], 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '201200000001',
        'errors' => $s[1] === 'failed' ? [['code' => 131026, 'title' => 'Message undeliverable']] : null,
    ]), $statuses)]);
}

/** @return list<string> the phones the Fake provider sent to */
function campaignSentTo(): array
{
    return array_map(fn (array $s): string => $s['to']->digits, app(FakeWhatsApp::class)->sent);
}

function campaignSends(string $ws, string $id): int
{
    return inWs($ws, fn (): int => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $id)->count());
}

/** The tick's work for one workspace (TickCommand reads on the owner connection, which can't see the test's data). */
function campaignTick(string $ws): void
{
    inWs($ws, fn () => app(CampaignTick::class)->run());
}

function campaignAudit(string $ws): array
{
    return inWs($ws, fn () => DB::connection('pgsql')->table('workspaces_audit_events')->where('workspace_id', $ws)->where('action', 'like', 'campaign.%')->orderBy('created_at')->orderBy('id')->pluck('action')->all());
}

beforeEach(function (): void {
    config(['trik.features.campaigns' => 'all', 'campaigns.quiet_hours' => '22:00-09:00', 'campaigns.timezone' => 'Africa/Cairo']);
    // noon in Cairo: outside quiet hours
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Africa/Cairo'));
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
    $this->number = campaignNumber($this->ws);
});

describe('drafts', function (): void {
    it('creates, lists, shows and edits a draft, with the template\'s category from the number', function (): void {
        $id = campaignCreate($this->owner['headers'], $this->number->id)->assertCreated()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.template.category', 'marketing')
            ->assertJsonPath('data.audience', ['purpose' => 'marketing', 'count' => null])
            ->assertJsonPath('data.stats', null)->assertJsonPath('data.created_by', $this->owner['user']->id)
            ->json('data.id');

        inboxAs($this->owner['headers'])->getJson('/v1/campaigns')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonCount(1, 'data');
        inboxAs($this->owner['headers'])->getJson('/v1/campaigns?status=sending')->assertOk()->assertJsonCount(0, 'data');
        inboxAs($this->owner['headers'])->getJson('/v1/campaigns?status=nope')->assertStatus(422);
        inboxAs($this->owner['headers'])->getJson('/v1/campaigns?cursor=forged')->assertStatus(400);
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertOk()->assertJsonPath('data.name', 'Winter sale');

        inboxAs($this->owner['headers'])->patchJson("/v1/campaigns/{$id}", ['name' => 'Order news', 'template' => ['name' => 'order_update', 'language' => 'ar']])
            ->assertOk()->assertJsonPath('data.name', 'Order news')->assertJsonPath('data.template.category', 'utility')
            ->assertJsonPath('data.audience.purpose', 'utility');

        expect(campaignAudit($this->ws))->toBe(['campaign.created', 'campaign.updated']);
    });

    it('takes approved marketing and utility templates of that number only', function (): void {
        campaignCreate($this->owner['headers'], $this->number->id, 'login_code')->assertStatus(422)->assertJsonPath('code', 'template-category-not-allowed');
        campaignCreate($this->owner['headers'], $this->number->id, 'draft_promo')->assertStatus(422)->assertJsonPath('code', 'template-not-approved');
        campaignCreate($this->owner['headers'], $this->number->id, 'unknown_one')->assertStatus(422)->assertJsonPath('code', 'template-not-approved');
        campaignCreate($this->owner['headers'], (string) Str::uuid())->assertStatus(422)->assertJsonPath('code', 'validation-failed');
        inboxAs($this->owner['headers'])->postJson('/v1/campaigns', ['name' => 'x', 'number_id' => $this->number->id, 'template' => ['name' => 'Bad Name', 'language' => 'ar']])->assertStatus(422);

        // another workspace's number is unknown here
        $other = ownerWithWorkspace('Other');
        $foreign = campaignNumber($other['workspace'], 'PNID-OTHER');
        campaignCreate($this->owner['headers'], $foreign->id)->assertStatus(422)->assertJsonPath('code', 'validation-failed');

        // a disconnected number
        inWs($this->ws, fn () => $this->number->forceFill(['status' => 'disconnected'])->save());
        campaignCreate($this->owner['headers'], $this->number->id)->assertStatus(422);
    });

    it('edits drafts only', function (): void {
        campaignOptIns($this->ws, 2);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addDay()->toIso8601String()])->assertStatus(202);

        inboxAs($this->owner['headers'])->patchJson("/v1/campaigns/{$id}", ['name' => 'Later'])->assertStatus(409)
            ->assertJsonPath('code', 'campaign-state')->assertJsonPath('status', 'scheduled');
    });
});

describe('access', function (): void {
    it('is for owners and admins only', function (): void {
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        $agent = teammate($this->ws, WorkspaceRole::Agent);
        $admin = teammate($this->ws, WorkspaceRole::Admin);

        inboxAs($agent['headers'])->getJson('/v1/campaigns')->assertForbidden();
        inboxAs($agent['headers'])->getJson("/v1/campaigns/{$id}")->assertForbidden();
        campaignCreate($agent['headers'], $this->number->id)->assertForbidden();
        inboxAs($agent['headers'])->patchJson("/v1/campaigns/{$id}", ['name' => 'x'])->assertForbidden();
        inboxAs($agent['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertForbidden();
        campaignSend($agent['headers'], $id)->assertForbidden();
        inboxAs($agent['headers'])->postJson("/v1/campaigns/{$id}/cancel")->assertForbidden();

        inboxAs($admin['headers'])->getJson("/v1/campaigns/{$id}")->assertOk();
        inboxAs($admin['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertOk();
        inboxAs($admin['headers'])->postJson("/v1/campaigns/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    });

    it('never shows or touches another workspace\'s campaign (IDOR)', function (): void {
        campaignOptIns($this->ws, 2);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        $other = ownerWithWorkspace('Other');

        inboxAs($other['headers'])->getJson("/v1/campaigns/{$id}")->assertNotFound();
        inboxAs($other['headers'])->patchJson("/v1/campaigns/{$id}", ['name' => 'mine'])->assertNotFound();
        inboxAs($other['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertNotFound();
        campaignSend($other['headers'], $id)->assertNotFound();
        inboxAs($other['headers'])->postJson("/v1/campaigns/{$id}/cancel")->assertNotFound();
        inboxAs($other['headers'])->getJson('/v1/campaigns')->assertOk()->assertJsonCount(0, 'data');
        // another workspace's header with this owner's token: not a member
        inboxAs([...$this->owner['headers'], ResolveWorkspace::HEADER => $other['workspace']])->getJson("/v1/campaigns/{$id}")->assertForbidden();

        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertOk()->assertJsonPath('data.status', 'draft');
    });

    it('is not there while the feature is off (404)', function (): void {
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        config(['trik.features.campaigns' => 'none']);

        inboxAs($this->owner['headers'])->getJson('/v1/campaigns')->assertNotFound();
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertNotFound();
        campaignCreate($this->owner['headers'], $this->number->id)->assertNotFound();
        campaignSend($this->owner['headers'], $id)->assertNotFound();
        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/cancel")->assertNotFound();
    });
});

describe('sending', function (): void {
    it('previews the audience, sends now, counts every status and completes', function (): void {
        $phones = campaignOptIns($this->ws, 5);
        inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones([$phones[4]], ConsentPurpose::Marketing, ConsentSource::StopWord));
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');

        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertOk()
            ->assertJsonPath('data.purpose', 'marketing')->assertJsonPath('data.audience_count', 4)
            ->assertJsonPath('data.daily_cap.fits', true)->assertJsonPath('data.quiet_hours.applies', true)
            ->assertJsonPath('data.quiet_hours.start', '22:00')->assertJsonPath('data.deferred_for_quiet_hours', false)
            ->assertJsonPath('data.problems', []);

        campaignSend($this->owner['headers'], $id)->assertStatus(202)->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.deferred_for_quiet_hours', false);

        // the start ran (sync queue): frozen audience, sent through the Fake provider, the opted-out number left out
        $sent = app(FakeWhatsApp::class)->sent;
        expect(campaignSentTo())->toEqualCanonicalizing(array_slice($phones, 0, 4));
        $show = inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'sending')->assertJsonPath('data.audience.count', 4)
            ->assertJsonPath('data.stats.total', 4)->assertJsonPath('data.stats.sent', 4)->assertJsonPath('data.stats.queued', 0);
        expect($show->json('data.started_at'))->not->toBeNull();

        // status webhooks move the counters, one statement per batch
        $wamids = array_column($sent, 'id');
        deliver($this->number, campaignStatuses('PNID-C1', [
            ...array_map(fn (string $w): array => [$w, 'delivered'], array_slice($wamids, 0, 3)),
            [$wamids[0], 'read'],
            [$wamids[3], 'failed'],
        ]));

        campaignTick($this->ws);
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.stats.sent', 0)->assertJsonPath('data.stats.delivered', 2)->assertJsonPath('data.stats.read', 1)
            ->assertJsonPath('data.stats.failed', 1)->assertJsonPath('data.stats.reached', ['sent' => 3, 'delivered' => 3, 'read' => 1]);

        // the counters agree with the sends
        $actual = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all());
        expect($actual)->toEqual(['delivered' => 2, 'read' => 1, 'failed' => 1]);
        expect(campaignAudit($this->ws))->toBe(['campaign.created', 'campaign.scheduled', 'campaign.started', 'campaign.completed']);
    });

    it('sends once for one Idempotency-Key, and refuses a second send', function (): void {
        campaignOptIns($this->ws, 3);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        $key = (string) Str::uuid();

        $first = campaignSend($this->owner['headers'], $id, [], $key)->assertStatus(202);
        campaignSend($this->owner['headers'], $id, [], $key)->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'));
        campaignSend($this->owner['headers'], $id)->assertStatus(409)->assertJsonPath('code', 'campaign-state');
        inboxAs($this->owner['headers'])->withHeaders([])->postJson("/v1/campaigns/{$id}/send")->assertStatus(400);

        expect(campaignSends($this->ws, $id))->toBe(3)->and(app(FakeWhatsApp::class)->sent)->toHaveCount(3);
    });

    it('refuses an empty audience and keeps the draft', function (): void {
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');

        campaignSend($this->owner['headers'], $id)->assertStatus(422)->assertJsonPath('code', 'campaign-audience-empty')->assertJsonPath('purpose', 'marketing');
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'draft');
    });

    it('sends utility templates to existing customers without an opt-in, except opt-outs', function (): void {
        $phones = campaignOptIns($this->ws, 2);
        inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones([$phones[0]], ConsentPurpose::Utility, ConsentSource::Manual));
        inWs($this->ws, fn () => app(ContactDirectory::class)->resolve(['201299999999' => null]));
        $id = campaignCreate($this->owner['headers'], $this->number->id, 'order_update')->json('data.id');

        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        expect(campaignSentTo())->toEqualCanonicalizing([$phones[1], '201299999999']);
    });

    it('refuses new campaigns while the workspace\'s billing is limited, and keeps the draft', function (): void {
        config(['trik.features.billing' => 'all']);
        campaignOptIns($this->ws, 1);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        inboxAs($this->owner['headers'])->getJson('/v1/billing/subscription')->assertOk(); // the trial starts
        $this->travel(15)->days();
        config(['sanctum.expiration' => null]);

        campaignSend($this->owner['headers'], $id)->assertStatus(402)->assertJsonPath('code', 'billing-required')->assertJsonPath('reason', 'trial_ended');
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'draft');
        expect(campaignSends($this->ws, $id))->toBe(0);

        config(['trik.features.billing' => 'none']); // billing off: no gate
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
    });

    it('refuses a campaign over the daily cap and leaves it a draft', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 2]);
        campaignOptIns($this->ws, 3);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');

        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertJsonPath('data.daily_cap.fits', false)->assertJsonPath('data.problems', ['broadcast-daily-cap']);
        campaignSend($this->owner['headers'], $id)->assertForbidden()->assertJsonPath('code', 'broadcast-daily-cap')->assertJsonPath('cap', 2)->assertJsonPath('audience_count', 3);
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'draft');
        expect(campaignSends($this->ws, $id))->toBe(0);
    });

    it('fails cleanly, never stuck, when the cap filled up before a scheduled start', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 4]);
        campaignOptIns($this->ws, 3);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addHour()->toIso8601String()])->assertStatus(202);

        // another broadcast takes most of today's cap meanwhile
        inWs($this->ws, fn () => app(SendBroadcast::class)->handle($this->number->id, (string) Str::uuid(), new TemplateMessage('summer_sale', 'ar'), [PhoneNumber::fromString('201277777777'), PhoneNumber::fromString('201277777778')]));
        $this->travel(61)->minutes();
        campaignTick($this->ws);

        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.failure.code', 'broadcast-daily-cap');
        expect(campaignSends($this->ws, $id))->toBe(0)->and(campaignAudit($this->ws))->toContain('campaign.failed');
    });

    it('fails a scheduled campaign whose template was paused meanwhile', function (): void {
        campaignOptIns($this->ws, 2);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addHour()->toIso8601String()])->assertStatus(202);
        app(FakeWhatsApp::class)->templates['summer_sale'] = new Template('summer_sale', 'ar', 'PAUSED', 'MARKETING');
        $this->travel(2)->hours(); // past the template cache

        campaignTick($this->ws);
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure.code', 'template-not-approved');
    });

    it('validates schedule_at', function (): void {
        campaignOptIns($this->ws, 1);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');

        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->subHour()->toIso8601String()])->assertStatus(422);
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addDays(31)->toIso8601String()])->assertStatus(422);
        campaignSend($this->owner['headers'], $id, ['schedule_at' => 'tomorrow-ish'])->assertStatus(422);
    });
});

describe('scheduling and the tick', function (): void {
    it('starts a scheduled campaign when due, once, whatever the ticks and jobs', function (): void {
        campaignOptIns($this->ws, 3);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        $at = now()->addHours(2)->startOfMinute();
        campaignSend($this->owner['headers'], $id, ['schedule_at' => $at->toIso8601String()])->assertStatus(202)
            ->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.schedule_at', $at->utc()->toIso8601String());

        campaignTick($this->ws);
        expect(campaignSends($this->ws, $id))->toBe(0);

        $this->travelTo($at->addMinute());
        campaignTick($this->ws);
        campaignTick($this->ws);
        expect(inWs($this->ws, fn () => app(StartCampaign::class)->handle($id)))->toBe(StartOutcome::Skipped);

        expect(campaignSends($this->ws, $id))->toBe(3)->and(app(FakeWhatsApp::class)->sent)->toHaveCount(3);
        expect(array_count_values(campaignAudit($this->ws))['campaign.started'])->toBe(1);
    });

    it('lets one of two concurrent starts through (the row lock)', function (): void {
        campaignOptIns($this->ws, 2);
        Queue::fake([DrainBroadcast::class]);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinutes(5)->toIso8601String()]);
        $this->travel(6)->minutes();

        $outcomes = inWs($this->ws, fn () => [app(StartCampaign::class)->handle($id), app(StartCampaign::class)->handle($id)]);
        expect($outcomes)->toBe([StartOutcome::Started, StartOutcome::Skipped])->and(campaignSends($this->ws, $id))->toBe(2);
    });

    it('holds marketing in quiet hours and moves the start to when they end', function (): void {
        campaignOptIns($this->ws, 2);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 23:30', 'Africa/Cairo'));
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        $nine = CarbonImmutable::parse('2026-12-16 09:00', 'Africa/Cairo')->utc()->toIso8601String();

        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertJsonPath('data.starts_at', $nine)->assertJsonPath('data.deferred_for_quiet_hours', true);
        campaignSend($this->owner['headers'], $id)->assertStatus(202)->assertJsonPath('data.schedule_at', $nine)->assertJsonPath('data.deferred_for_quiet_hours', true);
        campaignTick($this->ws);
        expect(campaignSends($this->ws, $id))->toBe(0);

        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:00:30', 'Africa/Cairo'));
        campaignTick($this->ws);
        expect(campaignSends($this->ws, $id))->toBe(2);
    });

    it('counts quiet hours in the workspace\'s time zone, not the config\'s', function (): void {
        campaignOptIns($this->ws, 1);
        inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['timezone' => 'Asia/Dubai'])->assertOk();
        // 21:30 in Cairo (the config's zone, not quiet yet) is 23:30 in Dubai: quiet there
        $this->travelTo(CarbonImmutable::parse('2026-12-15 21:30', 'Africa/Cairo'));
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        $nine = CarbonImmutable::parse('2026-12-16 09:00', 'Asia/Dubai')->utc()->toIso8601String();

        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")
            ->assertJsonPath('data.quiet_hours.timezone', 'Asia/Dubai')->assertJsonPath('data.starts_at', $nine);
        campaignSend($this->owner['headers'], $id)->assertStatus(202)->assertJsonPath('data.schedule_at', $nine)->assertJsonPath('data.deferred_for_quiet_hours', true);
        expect(campaignSends($this->ws, $id))->toBe(0);

        // another workspace keeps the default (Africa/Cairo): not quiet yet
        $other = ownerWithWorkspace('Cairo shop');
        $otherNumber = campaignNumber($other['workspace'], 'PNID-CAIRO');
        campaignOptIns($other['workspace'], 1);
        $cairo = campaignCreate($other['headers'], $otherNumber->id)->json('data.id');
        campaignSend($other['headers'], $cairo)->assertStatus(202)->assertJsonPath('data.deferred_for_quiet_hours', false);
    });

    it('moves a schedule inside quiet hours, and a send that would run into them', function (): void {
        campaignOptIns($this->ws, 120);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => CarbonImmutable::parse('2026-12-16 07:00', 'Africa/Cairo')->toIso8601String()])
            ->assertJsonPath('data.schedule_at', CarbonImmutable::parse('2026-12-16 09:00', 'Africa/Cairo')->utc()->toIso8601String());

        // 120 messages at 1 a second take 2 minutes: 21:59 would run past 22:00
        config(['whatsapp.default_messages_per_second' => 1]);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 21:59', 'Africa/Cairo'));
        $late = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $late)->assertJsonPath('data.deferred_for_quiet_hours', true)
            ->assertJsonPath('data.schedule_at', CarbonImmutable::parse('2026-12-16 09:00', 'Africa/Cairo')->utc()->toIso8601String());
    });

    it('defers a due marketing campaign that the tick finds in quiet hours', function (): void {
        campaignOptIns($this->ws, 1);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => CarbonImmutable::parse('2026-12-15 21:00', 'Africa/Cairo')->toIso8601String()]);
        // the scheduler was down until after 22:00
        $this->travelTo(CarbonImmutable::parse('2026-12-15 22:10', 'Africa/Cairo'));
        campaignTick($this->ws);

        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.deferred_for_quiet_hours', true)
            ->assertJsonPath('data.schedule_at', CarbonImmutable::parse('2026-12-16 09:00', 'Africa/Cairo')->utc()->toIso8601String());
        expect(campaignSends($this->ws, $id))->toBe(0)->and(campaignAudit($this->ws))->toContain('campaign.deferred');
    });

    it('sends utility templates in quiet hours', function (): void {
        campaignOptIns($this->ws, 1);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 23:30', 'Africa/Cairo'));
        $id = campaignCreate($this->owner['headers'], $this->number->id, 'order_update')->json('data.id');

        campaignSend($this->owner['headers'], $id)->assertJsonPath('data.deferred_for_quiet_hours', false);
        expect(campaignSends($this->ws, $id))->toBe(1);
    });

    it('wakes a broadcast whose drain jobs were lost', function (): void {
        campaignOptIns($this->ws, 3);
        Queue::fake([DrainBroadcast::class]);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id);
        Queue::assertPushed(DrainBroadcast::class, 1);

        campaignTick($this->ws);
        Queue::assertPushed(DrainBroadcast::class, 1); // moving recently: nothing to do

        inWs($this->ws, fn () => DB::table('whatsapp_broadcast_stats')->where('broadcast_id', $id)->update(['updated_at' => now()->subMinutes(10)]));
        campaignTick($this->ws);
        Queue::assertPushed(DrainBroadcast::class, 1 + (int) config('whatsapp.broadcast_drains'));
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'sending');
    });
});

describe('cancelling', function (): void {
    it('cancels a scheduled campaign: it never starts', function (): void {
        campaignOptIns($this->ws, 2);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addHour()->toIso8601String()]);

        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->travel(2)->hours();
        campaignTick($this->ws);

        expect(campaignSends($this->ws, $id))->toBe(0);
        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/cancel")->assertStatus(409)->assertJsonPath('code', 'campaign-state');
    });

    it('stops a campaign mid-send: no further message goes out', function (): void {
        config(['whatsapp.default_messages_per_second' => 2]);
        campaignOptIns($this->ws, 5);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');

        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        // the drain sent 2 and waits for the next second (the sync queue doesn't run the release)
        expect(app(FakeWhatsApp::class)->sent)->toHaveCount(2);

        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/cancel")->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.stats.cancelled', 3)
            ->assertJsonPath('data.stats.queued', 0)->assertJsonPath('data.stats.sent', 2);

        $this->travel(5)->seconds();
        inWs($this->ws, function () use ($id): void {
            DrainBroadcast::dispatch($this->number->id, $id, new TemplateMessage('summer_sale', 'ar'));
        });
        campaignTick($this->ws);

        expect(app(FakeWhatsApp::class)->sent)->toHaveCount(2);
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.stats.cancelled', 3);
        expect(campaignAudit($this->ws))->toContain('campaign.cancelled');
    });

    it('lets only one of two campaigns started at the same moment pass the daily cap', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 3]);
        Queue::fake([DrainBroadcast::class]);
        campaignOptIns($this->ws, 2);
        $a = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        $b = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        $at = now()->addMinutes(5)->toIso8601String();
        campaignSend($this->owner['headers'], $a, ['schedule_at' => $at])->assertStatus(202);
        campaignSend($this->owner['headers'], $b, ['schedule_at' => $at])->assertStatus(202);
        $this->travel(6)->minutes();

        $outcomes = inWs($this->ws, fn () => [app(StartCampaign::class)->handle($a), app(StartCampaign::class)->handle($b)]);
        expect($outcomes[0])->toBe(StartOutcome::Started)->and($outcomes[1])->not->toBe(StartOutcome::Started);
        expect(campaignSends($this->ws, $a))->toBe(2)->and(campaignSends($this->ws, $b))->toBe(0);
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$b}")->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure.code', 'broadcast-daily-cap');
    });

    it('keeps the counters right after duplicate and out-of-order status webhooks', function (): void {
        campaignOptIns($this->ws, 2);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        $w = array_column(app(FakeWhatsApp::class)->sent, 'id');

        deliver($this->number, campaignStatuses('PNID-C1', [[$w[0], 'read'], [$w[0], 'delivered'], [$w[0], 'read'], [$w[1], 'delivered'], [$w[1], 'delivered']]));
        deliver($this->number, campaignStatuses('PNID-C1', [[$w[0], 'delivered'], [$w[1], 'delivered']]));

        $stats = inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->json('data.stats');
        expect([$stats['sent'], $stats['delivered'], $stats['read'], $stats['failed']])->toBe([0, 1, 1, 0]);
        $actual = inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->where('broadcast_id', $id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all());
        expect($actual)->toEqual(['delivered' => 1, 'read' => 1]);
    });

    it('lets a STOP during a campaign leave its frozen audience alone but exclude the contact from later campaigns', function (): void {
        Queue::fake([DrainBroadcast::class]);
        $phones = campaignOptIns($this->ws, 2);
        $a = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $a)->assertStatus(202);
        expect(campaignSends($this->ws, $a))->toBe(2);

        inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones([$phones[0]], ConsentPurpose::Marketing, ConsentSource::Manual));
        inWs($this->ws, fn () => (new DrainBroadcast($this->number->id, $a, new TemplateMessage('summer_sale', 'ar')))->handle(app(ProviderRegistry::class)));
        expect(campaignSentTo())->toEqualCanonicalizing($phones);

        $b = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $b)->assertStatus(202);
        expect(campaignSends($this->ws, $b))->toBe(1);
    });
});

describe('scale', function (): void {
    it('freezes and queues 100,000 contacts in flat memory', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 200_000]);
        Queue::fake([DrainBroadcast::class]);
        inWs($this->ws, function (): void {
            DB::statement('insert into contacts_contacts (id, workspace_id, phone, created_at, updated_at)
                select uuidv7(), ?::uuid, (201100000000 + g)::text, now(), now() from generate_series(1, 100000) g', [$this->ws]);
            DB::statement("insert into contacts_consents (id, workspace_id, contact_id, channel, purpose, status, source, attested, created_at)
                select uuidv7(), workspace_id, id, 'whatsapp', 'marketing', 'granted', 'csv_import', true, now() from contacts_contacts");
        });
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinute()->toIso8601String()])->assertStatus(202);
        $this->travel(2)->minutes();

        $before = memory_get_usage();
        memory_reset_peak_usage();
        $outcome = inWs($this->ws, fn () => app(StartCampaign::class)->handle($id));
        $peak = memory_get_peak_usage() - $before;

        expect($outcome)->toBe(StartOutcome::Started)
            ->and(campaignSends($this->ws, $id))->toBe(100_000)
            ->and($peak)->toBeLessThan(16 * 1024 * 1024);
        Queue::assertPushed(DrainBroadcast::class, (int) config('whatsapp.broadcast_drains'));
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.audience.count', 100_000)->assertJsonPath('data.stats.queued', 100_000);
    });
});

describe('the System Lab', function (): void {
    it('sends a lab workspace\'s campaign through the lab provider, never WhatsApp', function (): void {
        Http::preventStrayRequests();
        $user = $this->owner['user'];
        $lab = app(SandboxWorkspaces::class)->create('Lab store', $user->id)->id;
        $headers = ['Authorization' => $this->owner['headers']['Authorization'], ResolveWorkspace::HEADER => $lab];
        $number = inWs($lab, fn (): array => app(LabNumbers::class)->create());
        inWs($lab, fn () => app(ContactConsents::class)->grantPhones(['201255550001', '201255550002'], ConsentPurpose::Marketing, ConsentSource::Manual, null, true));

        $id = inboxAs($headers)->postJson('/v1/campaigns', ['name' => 'Lab', 'number_id' => $number['id'], 'template' => ['name' => 'order_confirmation_ar', 'language' => 'ar']])
            ->assertCreated()->assertJsonPath('data.template.category', 'utility')->json('data.id');
        campaignSend($headers, $id)->assertStatus(202);

        inboxAs($headers)->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'sending')->assertJsonPath('data.stats.sent', 2);
        Http::assertNothingSent();
    });
});

describe('on a second shard', function (): void {
    beforeEach(function (): void {
        $this->shard2 = useSecondShard();
        config(['shards.placement' => 2]);
        $this->owner2 = ownerWithWorkspace('Shard Two');
        $this->ws2 = $this->owner2['workspace'];
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it('keeps campaigns, sends and counters on the workspace\'s shard, and the tick finds them there', function (): void {
        expect(shardOf($this->ws2)->getName())->toBe('shard_2');
        $number = campaignNumber($this->ws2, 'PNID-S2');
        campaignOptIns($this->ws2, 2);
        $id = campaignCreate($this->owner2['headers'], $number->id)->assertCreated()->json('data.id');
        campaignSend($this->owner2['headers'], $id, ['schedule_at' => now()->addMinutes(5)->toIso8601String()])->assertStatus(202);

        $this->travel(6)->minutes();
        // the real tick when shard 2 is committed data (locally); the workspace's part of it inside CI's two-shard run
        foreach (['starts it', 'completes it'] as $_) {
            secondShardIsConfigured() ? campaignTick($this->ws2) : $this->artisan('campaigns:tick')->assertSuccessful();
        }

        inboxAs($this->owner2['headers'])->getJson("/v1/campaigns/{$id}")->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.stats.sent', 2);
        expect(inWs($this->ws2, fn () => $this->shard2->table('campaigns_campaigns')->count()))->toBe(1)
            ->and(DB::connection('owner')->table('campaigns_campaigns')->where('id', $id)->count())->toBe(0)
            ->and(DB::connection('owner')->table('whatsapp_broadcast_sends')->where('broadcast_id', $id)->count())->toBe(0);

        // the first shard's owner can't see it
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertNotFound();
    });
});
