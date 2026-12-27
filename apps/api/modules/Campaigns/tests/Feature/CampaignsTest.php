<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveWorkspace;
use App\Support\Limits\LimitScope;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Billing\Application\AccessCache;
use Modules\Campaigns\Application\CampaignParts;
use Modules\Campaigns\Application\CampaignTick;
use Modules\Campaigns\Application\Jobs\ContinueCampaignJob;
use Modules\Campaigns\Application\Jobs\StartCampaignJob;
use Modules\Campaigns\Application\StartCampaign;
use Modules\Campaigns\Domain\StartOutcome;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\Segments;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Platform\Application\PlatformAccountLimits;
use Modules\WhatsApp\Application\BroadcastStats;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\DailyBroadcastLimit;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\Jobs\ResumeBroadcastDrain;
use Modules\WhatsApp\Application\LabNumbers;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\RecountBroadcast;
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

it('answers a new campaign with the same fields a later read gives', function (): void {
    $made = campaignCreate($this->owner['headers'], $this->number->id)->assertCreated()->json('data');
    expect($made)->toMatchArray(['deferred_for_quiet_hours' => false, 'deferred_for_daily_limit' => false, 'parts' => null])
        ->and(inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$made['id']}")->assertOk()->json('data'))->toEqual($made);
});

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
            ->assertJsonPath('data.audience', ['purpose' => 'marketing', 'count' => null, 'segment_id' => null])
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
    it('sends to a dynamic segment only (#75, #124)', function (): void {
        $phones = campaignOptIns($this->ws, 5);
        inWs($this->ws, fn () => DB::table('contacts_contacts')->whereIn('phone', [$phones[0], $phones[1], $phones[4]])->update(['language' => 'en']));
        inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones([$phones[4]], ConsentPurpose::Marketing, ConsentSource::StopWord));
        $segment = inWs($this->ws, fn () => app(Segments::class)->create(['name' => 'English', 'definition' => ['match' => 'all', 'rules' => [['field' => 'language', 'op' => 'eq', 'value' => 'en']]]], null))->id;

        $other = ownerWithWorkspace('Other');
        $foreign = inWs($other['workspace'], fn () => app(Segments::class)->create(['name' => 'X', 'definition' => ['match' => 'all', 'rules' => []]], null))->id;
        campaignCreate($this->owner['headers'], $this->number->id, extra: ['segment_id' => $foreign])->assertStatus(422)->assertJsonValidationErrors(['segment_id']);

        $id = campaignCreate($this->owner['headers'], $this->number->id, extra: ['segment_id' => $segment])->assertCreated()->assertJsonPath('data.audience.segment_id', $segment)->json('data.id');
        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertOk()->assertJsonPath('data.audience_count', 2);
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        expect(campaignSentTo())->toEqualCanonicalizing([$phones[0], $phones[1]]);
    });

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

    it('completes a campaign whose worker was killed before it wrote the counters, with the right numbers', function (): void {
        campaignOptIns($this->ws, 4);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        inWs($this->ws, fn () => DB::update('update whatsapp_broadcast_stats set queued = 3, sent = 1 where broadcast_id = ?', [$id])); // as v1.11.0 left it

        campaignTick($this->ws);
        expect(campaignGet($this->owner['headers'], $id)['status'])->toBe('sending'); // it waited for those three for ever
        inWs($this->ws, fn () => app(RecountBroadcast::class)->handle($id)); // whatsapp:sweep, every minute
        campaignTick($this->ws);

        expect(campaignGet($this->owner['headers'], $id))->toMatchArray(['status' => 'completed'])
            ->and(campaignGet($this->owner['headers'], $id)['stats'])->toMatchArray(['queued' => 0, 'sent' => 4])
            ->and(campaignSentTo())->toHaveCount(4);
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

    it('refuses only a daily limit of 0 (nothing could ever be sent) and leaves it a draft', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 0]);
        campaignOptIns($this->ws, 3);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');

        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertJsonPath('data.daily_cap.fits', false)
            ->assertJsonPath('data.split', null)->assertJsonPath('data.problems', ['broadcast-daily-cap']);
        campaignSend($this->owner['headers'], $id)->assertForbidden()->assertJsonPath('code', 'broadcast-daily-cap')->assertJsonPath('cap', 0);
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'draft');
        expect(campaignSends($this->ws, $id))->toBe(0);
    });

    it('sends what is left today when the limit filled up before a scheduled start, and keeps the rest for tomorrow', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 4]);
        campaignOptIns($this->ws, 3);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addHour()->toIso8601String()])->assertStatus(202);

        // another broadcast takes most of today's limit meanwhile
        inWs($this->ws, fn () => app(SendBroadcast::class)->handle($this->number->id, (string) Str::uuid(), new TemplateMessage('summer_sale', 'ar'), [PhoneNumber::fromString('201277777777'), PhoneNumber::fromString('201277777778')]));
        $this->travel(61)->minutes();
        campaignTick($this->ws);

        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'sending')
            ->assertJsonPath('data.audience.count', 3)->assertJsonPath('data.parts.current', 1)->assertJsonPath('data.parts.total', 2)
            ->assertJsonPath('data.parts.remaining_recipients', 1)->assertJsonPath('data.failure', null);
        expect(campaignSends($this->ws, $id))->toBe(2)->and(campaignAudit($this->ws))->toContain('campaign.started');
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

    it('wakes a broadcast whose drain jobs were lost, without piling up drains while it stays stalled', function (): void {
        campaignOptIns($this->ws, 3);
        Queue::fake([DrainBroadcast::class, ResumeBroadcastDrain::class]);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id);
        Queue::assertPushed(DrainBroadcast::class, 1);

        campaignTick($this->ws);
        Queue::assertPushed(DrainBroadcast::class, 1); // moving recently: nothing to do
        Queue::assertNotPushed(ResumeBroadcastDrain::class);

        config(['queue.default' => 'database']); // a real queue: the wake's drains are unique there (not on sync)
        inWs($this->ws, fn () => DB::table('whatsapp_broadcast_stats')->where('broadcast_id', $id)->update(['updated_at' => now()->subMinutes(10)]));
        campaignTick($this->ws);
        $drains = (int) config('whatsapp.broadcast_drains');
        Queue::assertPushed(ResumeBroadcastDrain::class, $drains);
        Queue::assertPushed(ResumeBroadcastDrain::class, fn (ResumeBroadcastDrain $job): bool => $job->broadcastId === $id && $job->slot === $drains);
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'sending');

        // still stalled a minute later (an outage): the slots' drains are still queued, so nothing more is added
        $this->travel(1)->minutes();
        campaignTick($this->ws);
        campaignTick($this->ws);
        Queue::assertPushed(ResumeBroadcastDrain::class, $drains);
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
        config(['whatsapp.broadcast_run_seconds' => 0]); // one message a run
        Queue::fake([DrainBroadcast::class]);
        campaignOptIns($this->ws, 5);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');

        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        $run = fn () => inWs($this->ws, fn () => (new DrainBroadcast($this->number->id, $id, new TemplateMessage('summer_sale', 'ar')))->handle(app(ProviderRegistry::class)));
        $run();
        $run();
        expect(app(FakeWhatsApp::class)->sent)->toHaveCount(2);

        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/cancel")->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.stats.cancelled', 3)
            ->assertJsonPath('data.stats.queued', 0)->assertJsonPath('data.stats.sent', 2);

        $this->travel(5)->seconds();
        $run();
        campaignTick($this->ws);

        expect(app(FakeWhatsApp::class)->sent)->toHaveCount(2);
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.stats.cancelled', 3);
        expect(campaignAudit($this->ws))->toContain('campaign.cancelled');
    });

    it('shares the daily limit between two campaigns started at the same moment: the second sends what is left', function (): void {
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
        expect($outcomes)->toBe([StartOutcome::Started, StartOutcome::Started]);
        expect(campaignSends($this->ws, $a))->toBe(2)->and(campaignSends($this->ws, $b))->toBe(1);
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$b}")->assertJsonPath('data.status', 'sending')
            ->assertJsonPath('data.parts.current', 1)->assertJsonPath('data.parts.remaining_recipients', 1);
        expect(inWs($this->ws, fn () => app(BroadcastStats::class)->dailyUsage()))->toMatchArray(['cap' => 3, 'used' => 3, 'remaining' => 0]);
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

        // over `campaigns.start.single_max`: written in steps, then today's part a queue chunk per transaction
        Queue::fake([DrainBroadcast::class, ContinueCampaignJob::class]);
        config(['campaigns.start.budget_seconds' => 600, 'campaigns.start.queue_chunk' => 25_000]);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $outcome = inWs($this->ws, fn () => app(StartCampaign::class)->handle($id));
        expect($outcome)->toBe(StartOutcome::Started)->and(campaignSends($this->ws, $id))->toBe(25_000);
        Queue::assertPushed(ContinueCampaignJob::class, 1); // the rest of today's part, at once
        $continued = inWs($this->ws, fn () => app(CampaignParts::class)->handle($id));
        $peak = memory_get_peak_usage() - $before;

        expect($continued)->toBe(StartOutcome::Started)
            ->and(campaignSends($this->ws, $id))->toBe(100_000)
            ->and($peak)->toBeLessThan(16 * 1024 * 1024);
        expect(campaignGet($this->owner['headers'], $id)['parts'])->toMatchArray(['current' => 1, 'remaining_recipients' => 0]);
        expect(inWs($this->ws, fn () => Campaign::query()->find($id)?->part_filling))->toBeFalse();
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

        // counters that were lost with a worker are found and put right there too
        inWs($this->ws2, fn () => DB::update('update whatsapp_broadcast_stats set queued = 1, sent = 1, updated_at = ? where broadcast_id = ?', [now()->subHour(), $id]));
        secondShardIsConfigured() ? inWs($this->ws2, fn () => app(RecountBroadcast::class)->handle($id)) : $this->artisan('whatsapp:sweep')->assertSuccessful();
        $counts = inWs($this->ws2, fn () => app(BroadcastStats::class)->of($id));
        expect([$counts->queued, $counts->sent])->toBe([0, 2]);

        // the first shard's owner can't see it
        inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$id}")->assertNotFound();
    });
});

/** The campaign as the API shows it. @return array<string, mixed> */
function campaignGet(array $headers, string $id): array
{
    return inboxAs($headers)->getJson("/v1/campaigns/{$id}")->assertOk()->json('data');
}

function campaignPending(string $ws, string $id): int
{
    return inWs($ws, fn (): int => DB::table('campaigns_pending_recipients')->where('campaign_id', $id)->count());
}

/** An instant in Cairo (the workspace's time zone), as the API writes it. */
function campaignCairo(string $at): string
{
    return CarbonImmutable::parse($at, 'Africa/Cairo')->utc()->toIso8601String();
}

describe('sending in parts (over the daily broadcast limit)', function (): void {
    beforeEach(function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 2, 'sanctum.expiration' => null]);
    });

    it('previews the split, sends part 1 now and the rest on the next days after quiet hours, then completes', function (): void {
        campaignOptIns($this->ws, 5);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');

        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertOk()
            ->assertJsonPath('data.daily_cap.cap', 2)->assertJsonPath('data.daily_cap.source', 'default')->assertJsonPath('data.daily_cap.fits', false)
            ->assertJsonPath('data.daily_cap.timezone', 'Africa/Cairo')->assertJsonPath('data.daily_cap.resets_at', campaignCairo('2026-12-16 00:00'))
            ->assertJsonPath('data.split', ['parts' => 3, 'first_part' => 2, 'per_day' => 2, 'last_part' => 1, 'first_part_at' => campaignCairo('2026-12-15 12:00'),
                'next_part_at' => campaignCairo('2026-12-16 09:00'), 'last_part_at' => campaignCairo('2026-12-17 09:00')])
            ->assertJsonPath('data.problems', []);

        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        $c = campaignGet($this->owner['headers'], $id);
        expect($c['status'])->toBe('sending')->and($c['audience']['count'])->toBe(5)
            ->and($c['parts'])->toBe(['current' => 1, 'total' => 3, 'remaining_recipients' => 3, 'skipped_recipients' => 0, 'next_at' => campaignCairo('2026-12-16 09:00'), 'remaining_cancelled_at' => null])
            ->and(campaignSentTo())->toHaveCount(2)->and(campaignPending($this->ws, $id))->toBe(3);

        // late in the evening and after midnight inside quiet hours: nothing more, and it is not completed
        foreach (['2026-12-15 23:30', '2026-12-16 08:00'] as $at) {
            $this->travelTo(CarbonImmutable::parse($at, 'Africa/Cairo'));
            campaignTick($this->ws);
            expect(campaignGet($this->owner['headers'], $id)['status'])->toBe('sending')->and(campaignSentTo())->toHaveCount(2);
        }

        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));
        campaignTick($this->ws);
        expect(campaignGet($this->owner['headers'], $id)['parts'])->toMatchArray(['current' => 2, 'total' => 3, 'remaining_recipients' => 1, 'next_at' => campaignCairo('2026-12-17 09:00')])
            ->and(campaignSentTo())->toHaveCount(4);

        $this->travelTo(CarbonImmutable::parse('2026-12-17 09:01', 'Africa/Cairo'));
        campaignTick($this->ws);
        campaignTick($this->ws);
        $c = campaignGet($this->owner['headers'], $id);
        expect($c['status'])->toBe('completed')->and($c['parts'])->toMatchArray(['current' => 3, 'total' => 3, 'remaining_recipients' => 0, 'next_at' => null])
            ->and($c['stats']['total'])->toBe(5)->and(array_unique(campaignSentTo()))->toHaveCount(5)
            ->and(campaignPending($this->ws, $id))->toBe(0)
            ->and(campaignAudit($this->ws))->toContain('campaign.part_started', 'campaign.completed');
    });

    it('starts the next part at midnight in the workspace\'s time zone, not UTC (utility: no quiet hours)', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 23:30', 'Africa/Cairo')); // 21:30 UTC
        campaignOptIns($this->ws, 3);
        $id = campaignCreate($this->owner['headers'], $this->number->id, 'order_update')->json('data.id');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        expect(campaignGet($this->owner['headers'], $id)['parts']['next_at'])->toBe('2026-12-15T22:00:00+00:00')->and(campaignSentTo())->toHaveCount(2);

        $this->travelTo(CarbonImmutable::parse('2026-12-15 23:59', 'Africa/Cairo'));
        campaignTick($this->ws);
        expect(campaignSentTo())->toHaveCount(2);

        // a new day in Cairo while UTC is still on the 15th: the limit starts again and part 2 goes out
        $this->travelTo(CarbonImmutable::parse('2026-12-16 00:00:30', 'Africa/Cairo'));
        expect(now()->utc()->toDateString())->toBe('2026-12-15');
        campaignTick($this->ws);
        expect(campaignSentTo())->toHaveCount(3)
            ->and(inWs($this->ws, fn () => app(BroadcastStats::class)->dailyUsage()))->toMatchArray(['cap' => 2, 'used' => 1, 'remaining' => 1]);
    });

    it('starts the next part at 00:00 the day after Cairo\'s clocks go forward at midnight (not 01:00)', function (): void {
        // 2027-04-30 00:00 EET does not exist (clocks jump to 01:00 EEST); 2027-05-01 starts at 00:00 EEST = 21:00 UTC
        $this->travelTo(CarbonImmutable::parse('2027-04-30 10:00', 'Africa/Cairo'));
        campaignOptIns($this->ws, 3);
        $id = campaignCreate($this->owner['headers'], $this->number->id, 'order_update')->json('data.id');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        expect(campaignGet($this->owner['headers'], $id)['parts']['next_at'])->toBe('2027-04-30T21:00:00+00:00')
            ->and(inWs($this->ws, fn () => app(DailyBroadcastLimit::class)->nextDayStart($this->ws)->toIso8601String()))->toBe('2027-04-30T21:00:00+00:00');
    });

    it('re-checks consent for each later part: a customer who opted out or was blocked after the start gets nothing more', function (): void {
        $phones = campaignOptIns($this->ws, 4);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        $later = array_values(array_diff($phones, campaignSentTo()));
        expect($later)->toHaveCount(2);
        inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones([$later[0]], ConsentPurpose::Marketing, ConsentSource::StopWord));
        inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', $later[1])->update(['blocked_at' => now()]));

        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));
        campaignTick($this->ws);
        campaignTick($this->ws);
        expect(campaignSentTo())->toHaveCount(2)->not->toContain($later[0])->not->toContain($later[1]);
        expect(campaignGet($this->owner['headers'], $id))->toMatchArray(['status' => 'completed'])
            ->and(campaignGet($this->owner['headers'], $id)['parts'])->toMatchArray(['current' => 2, 'remaining_recipients' => 0, 'skipped_recipients' => 2]);
    });

    it('lets the seller cancel the remaining parts between parts: today\'s part stays, the rest never goes', function (): void {
        campaignOptIns($this->ws, 5);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);

        // not theirs: another workspace's owner gets 404, an agent of this one 403
        $other = ownerWithWorkspace('Other Store');
        inboxAs($other['headers'])->postJson("/v1/campaigns/{$id}/cancel-remaining")->assertNotFound();
        inboxAs(teammate($this->ws, WorkspaceRole::Agent)['headers'])->postJson("/v1/campaigns/{$id}/cancel-remaining")->assertForbidden();

        $c = inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/cancel-remaining")->assertOk()->json('data');
        expect($c['status'])->toBe('sending')->and($c['parts'])->toMatchArray(['current' => 1, 'total' => 1, 'remaining_recipients' => 0, 'next_at' => null])
            ->and($c['parts']['remaining_cancelled_at'])->not->toBeNull()->and(campaignPending($this->ws, $id))->toBe(0);
        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/cancel-remaining")->assertStatus(409)->assertJsonPath('code', 'campaign-no-remaining-parts');

        campaignTick($this->ws);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));
        campaignTick($this->ws);
        expect(campaignGet($this->owner['headers'], $id)['status'])->toBe('completed')->and(campaignSentTo())->toHaveCount(2)
            ->and(campaignAudit($this->ws))->toContain('campaign.remaining_cancelled');
        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/cancel-remaining")->assertStatus(409)->assertJsonPath('code', 'campaign-state');
    });

    it('cancels the remaining parts with the campaign', function (): void {
        campaignOptIns($this->ws, 5);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.parts.remaining_recipients', 0);
        expect(campaignPending($this->ws, $id))->toBe(0);

        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));
        campaignTick($this->ws);
        expect(campaignSentTo())->toHaveCount(2);
    });

    it('moves the start to tomorrow when nothing is left of today\'s limit', function (): void {
        inWs($this->ws, fn () => app(SendBroadcast::class)->handle($this->number->id, (string) Str::uuid(), new TemplateMessage('summer_sale', 'ar'), [PhoneNumber::fromString('201277777777'), PhoneNumber::fromString('201277777778')]));
        campaignOptIns($this->ws, 2);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertJsonPath('data.starts_at', campaignCairo('2026-12-16 09:00'))
            ->assertJsonPath('data.split.parts', 1);

        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        expect(campaignGet($this->owner['headers'], $id))->toMatchArray(['status' => 'scheduled', 'deferred_for_daily_limit' => true, 'schedule_at' => campaignCairo('2026-12-16 09:00')])
            ->and(campaignSends($this->ws, $id))->toBe(0);

        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));
        campaignTick($this->ws);
        expect(campaignSends($this->ws, $id))->toBe(2)->and(campaignGet($this->owner['headers'], $id)['parts']['total'])->toBe(1);
    });

    it('sends each part once, however many times it is run', function (): void {
        campaignOptIns($this->ws, 4);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));

        $runs = inWs($this->ws, fn () => [app(CampaignParts::class)->handle($id), app(CampaignParts::class)->handle($id)]);
        expect($runs)->toBe([StartOutcome::Started, StartOutcome::Skipped])->and(campaignSends($this->ws, $id))->toBe(4)
            ->and(campaignGet($this->owner['headers'], $id)['stats']['total'])->toBe(4)->and(campaignPending($this->ws, $id))->toBe(0);
    });

    it('stops the remaining parts, with the reason, when the number is disconnected before the next one', function (): void {
        campaignOptIns($this->ws, 4);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        inWs($this->ws, fn () => DB::table('whatsapp_numbers')->where('id', $this->number->id)->update(['status' => 'disconnected']));

        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));
        campaignTick($this->ws);
        campaignTick($this->ws);
        $c = campaignGet($this->owner['headers'], $id);
        expect($c['status'])->toBe('completed')->and($c['failure']['code'])->toBe('number-disconnected')
            ->and($c['parts'])->toMatchArray(['current' => 1, 'remaining_recipients' => 0])->and(campaignSends($this->ws, $id))->toBe(2)
            ->and(campaignAudit($this->ws))->toContain('campaign.remaining_stopped');
    });

    it('uses the plan\'s daily limit where billing is on, the HQ override over it, and keeps the plan\'s terms until renewal', function (): void {
        config(['trik.features.billing' => 'all']);
        inboxAs($this->owner['headers'])->getJson('/v1/billing/subscription')->assertOk(); // the trial (Growth)
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        $preview = fn () => inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertOk()->json('data.daily_cap');

        expect($preview())->toMatchArray(['cap' => 50_000, 'source' => 'plan', 'plan' => 'growth']);
        // a change in HQ waits for the subscription's next term
        setPlan('growth', ['daily_broadcast_limit' => 7]);
        expect($preview())->toMatchArray(['cap' => 50_000, 'source' => 'plan']);

        Catalog::table('platform_limit_overrides')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws,
            'key' => 'broadcast_daily_cap', 'value' => 3, 'reason' => 'test', 'updated_at' => now()]);
        PlatformAccountLimits::invalidate(LimitScope::Workspace, $this->ws);
        expect($preview())->toMatchArray(['cap' => 3, 'source' => 'override', 'plan' => null]);

        // billing off: the default
        config(['trik.features.billing' => 'none']);
        Catalog::table('platform_limit_overrides')->where('workspace_id', $this->ws)->delete();
        PlatformAccountLimits::invalidate(LimitScope::Workspace, $this->ws);
        expect($preview())->toMatchArray(['cap' => 2, 'source' => 'default', 'plan' => null]);
    });

    it('keeps the lower of the default and the last terms\' limit once the subscription is cancelled or expired (#554)', function (): void {
        config(['trik.features.billing' => 'all']);
        inboxAs($this->owner['headers'])->getJson('/v1/billing/subscription')->assertOk(); // the trial (Growth, 50,000)
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        $preview = fn () => inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertOk()->json('data.daily_cap');
        $status = function (string $status): void {
            inWs($this->ws, function () use ($status): void {
                DB::table('billing_subscriptions')->where('workspace_id', $this->ws)->update(['status' => $status]);
                AccessCache::invalidate($this->ws);
            });
        };

        foreach (['cancelled', 'expired'] as $ended) {
            $status($ended);
            // the default (2 in these tests) is lower than Growth's 50,000: it applies, never more
            expect($preview())->toMatchArray(['cap' => 2, 'source' => 'plan', 'plan' => 'growth']);
            // a default higher than the plan's limit doesn't lift it either
            config(['trik.limits.broadcast_daily_cap.default' => 80_000]);
            expect($preview())->toMatchArray(['cap' => 50_000, 'source' => 'plan', 'plan' => 'growth']);
            config(['trik.limits.broadcast_daily_cap.default' => 2]);
        }
        $status('active');
        expect($preview())->toMatchArray(['cap' => 50_000, 'source' => 'plan']);
    });
});

/** `$count` contacts with marketing consent, written in two statements (201300000001…). */
function campaignSeed(string $ws, int $count): void
{
    inWs($ws, function () use ($ws, $count): void {
        DB::statement('insert into contacts_contacts (id, workspace_id, phone, created_at, updated_at)
            select uuidv7(), ?::uuid, (201300000000 + g)::text, now(), now() from generate_series(1, ?) g', [$ws, $count]);
        DB::statement("insert into contacts_consents (id, workspace_id, contact_id, channel, purpose, status, source, attested, created_at)
            select uuidv7(), workspace_id, id, 'whatsapp', 'marketing', 'granted', 'csv_import', true, now() from contacts_contacts where workspace_id = ?::uuid", [$ws]);
    });
}

function campaignStart(string $ws, string $id): StartOutcome
{
    return inWs($ws, fn (): StartOutcome => app(StartCampaign::class)->handle($id));
}

function campaignState(string $ws, string $id): ?array
{
    return inWs($ws, fn (): ?array => Campaign::query()->find($id)?->prepare_state);
}

describe('starting a big audience in steps (#554)', function (): void {
    beforeEach(function (): void {
        Queue::fake([DrainBroadcast::class]);
        config(['sanctum.expiration' => null, 'campaigns.start.chunk' => 1_000]);
    });

    it('writes 120,000 recipients a chunk per transaction, then queues today\'s part in one short one', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 20_000, 'campaigns.start.chunk' => 5_000]);
        campaignSeed($this->ws, 120_000);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinute()->toIso8601String()])->assertStatus(202);
        $this->travel(2)->minutes();

        // the budget spent after one chunk: still scheduled, nothing queued, the parts runner leaves it alone
        config(['campaigns.start.budget_seconds' => 0]);
        expect(campaignStart($this->ws, $id))->toBe(StartOutcome::Preparing)
            ->and(campaignPending($this->ws, $id))->toBe(5_000)->and(campaignSends($this->ws, $id))->toBe(0)
            ->and(campaignState($this->ws, $id))->toMatchArray(['purpose' => 'marketing', 'count' => 5_000, 'done' => false])
            ->and(inWs($this->ws, fn () => app(CampaignParts::class)->handle($id)))->toBe(StartOutcome::Skipped)
            ->and(campaignGet($this->owner['headers'], $id)['status'])->toBe('scheduled');

        config(['campaigns.start.budget_seconds' => 600]);
        // Measured as work, not wall time: a loaded CI runner made a 60 s bound flaky. Statements are what grows if
        // the start ever goes per recipient (120,000+); in chunks of 5,000 it is a few dozen whatever the machine.
        $statements = 0;
        DB::listen(function () use (&$statements): void {
            $statements++;
        });
        $started = microtime(true);
        $outcome = campaignStart($this->ws, $id);
        $seconds = microtime(true) - $started;
        fwrite(STDERR, sprintf('campaign start in steps, 120,000 recipients: %.1f s, %d statements'.PHP_EOL, $seconds, $statements));

        $c = campaignGet($this->owner['headers'], $id);
        expect($outcome)->toBe(StartOutcome::Started)
            ->and(campaignSends($this->ws, $id))->toBe(20_000)->and(campaignPending($this->ws, $id))->toBe(100_000)
            ->and($c['status'])->toBe('sending')->and($c['audience']['count'])->toBe(120_000)
            ->and($c['parts'])->toMatchArray(['current' => 1, 'total' => 6, 'remaining_recipients' => 100_000, 'skipped_recipients' => 0])
            ->and(campaignState($this->ws, $id))->toBeNull()
            ->and($statements)->toBeLessThan(1_000);
        $ordinals = inWs($this->ws, fn () => DB::table('campaigns_pending_recipients')->where('campaign_id', $id)
            ->selectRaw('count(distinct phone) as phones, min(ordinal) as low, max(ordinal) as high')->first());
        expect((int) $ordinals->phones)->toBe(100_000)->and((int) $ordinals->low)->toBe(20_001)->and((int) $ordinals->high)->toBe(120_000);
    });

    it('drops what it wrote when cancelled midway, and a later run does nothing', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 2, 'campaigns.start.budget_seconds' => 0, 'campaigns.start.chunk' => 100]);
        campaignSeed($this->ws, 500);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinute()->toIso8601String()])->assertStatus(202);
        $this->travel(2)->minutes();
        expect(campaignStart($this->ws, $id))->toBe(StartOutcome::Preparing)->and(campaignPending($this->ws, $id))->toBe(100);

        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        expect(campaignPending($this->ws, $id))->toBe(0)->and(campaignState($this->ws, $id))->toBeNull()
            ->and(campaignStart($this->ws, $id))->toBe(StartOutcome::Skipped)->and(campaignPending($this->ws, $id))->toBe(0)
            ->and(campaignSends($this->ws, $id))->toBe(0);
    });

    it('starts over when what was written has gone stale, and fails cleanly', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 2, 'campaigns.start.budget_seconds' => 0, 'campaigns.start.chunk' => 100, 'campaigns.start.prepare_minutes' => 60]);
        campaignSeed($this->ws, 250);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinute()->toIso8601String()])->assertStatus(202);
        $this->travel(2)->minutes();
        campaignStart($this->ws, $id);
        campaignStart($this->ws, $id);
        expect(campaignState($this->ws, $id)['count'])->toBe(200);

        $this->travel(61)->minutes();
        expect(campaignStart($this->ws, $id))->toBe(StartOutcome::Preparing)
            ->and(campaignState($this->ws, $id)['count'])->toBe(100)->and(campaignPending($this->ws, $id))->toBe(100);

        // the template is paused meanwhile: failed, and the rows are gone
        app(FakeWhatsApp::class)->templates['summer_sale'] = new Template('summer_sale', 'ar', 'PAUSED', 'MARKETING', [['type' => 'BODY', 'text' => 'Sale!']]);
        $this->travel(2)->hours(); // past the template cache (and stale again: it would start over)
        expect(campaignStart($this->ws, $id))->toBe(StartOutcome::Failed)
            ->and(campaignPending($this->ws, $id))->toBe(0)->and(campaignState($this->ws, $id))->toBeNull();
    });

    it('moves the start to tomorrow when today\'s limit was used up while it was writing', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 2, 'campaigns.start.budget_seconds' => 0, 'campaigns.start.chunk' => 2]);
        campaignSeed($this->ws, 5);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinute()->toIso8601String()])->assertStatus(202);
        $this->travel(2)->minutes();
        expect(campaignStart($this->ws, $id))->toBe(StartOutcome::Preparing);

        inWs($this->ws, fn () => app(SendBroadcast::class)->handle($this->number->id, (string) Str::uuid(), new TemplateMessage('summer_sale', 'ar'), [PhoneNumber::fromString('201277777777'), PhoneNumber::fromString('201277777778')]));
        config(['campaigns.start.budget_seconds' => 600]);
        expect(campaignStart($this->ws, $id))->toBe(StartOutcome::Deferred)
            ->and(campaignGet($this->owner['headers'], $id))->toMatchArray(['status' => 'scheduled', 'deferred_for_daily_limit' => true, 'schedule_at' => campaignCairo('2026-12-16 09:00')])
            ->and(campaignPending($this->ws, $id))->toBe(0)->and(campaignState($this->ws, $id))->toBeNull()->and(campaignSends($this->ws, $id))->toBe(0);

        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));
        expect(campaignStart($this->ws, $id))->toBe(StartOutcome::Started)->and(campaignSends($this->ws, $id))->toBe(2)
            ->and(campaignGet($this->owner['headers'], $id)['parts'])->toMatchArray(['current' => 1, 'remaining_recipients' => 3]);
    });

    it('queues a big day\'s part a chunk per transaction, resumable, as one part', function (): void {
        Queue::fake([DrainBroadcast::class, ContinueCampaignJob::class]);
        config(['trik.limits.broadcast_daily_cap.default' => 100, 'campaigns.start.single_max' => 3, 'campaigns.start.queue_chunk' => 2, 'campaigns.start.budget_seconds' => 600]);
        campaignSeed($this->ws, 7);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinute()->toIso8601String()])->assertStatus(202);
        $this->travel(2)->minutes();

        // the audience (7) is over single_max: written in steps; today's part (all 7 fit) goes 2 per transaction
        expect(campaignStart($this->ws, $id))->toBe(StartOutcome::Started)->and(campaignSends($this->ws, $id))->toBe(2);
        Queue::assertPushed(ContinueCampaignJob::class, 1);
        $row = inWs($this->ws, fn () => Campaign::query()->find($id));
        expect($row->part_filling)->toBeTrue()->and($row->part)->toBe(1)->and($row->remaining_count)->toBe(5)
            ->and($row->next_part_at?->isFuture())->toBeFalse();

        // the job was lost: the tick finds the part due and continues it; one chunk per run with no time budget
        config(['campaigns.start.budget_seconds' => 0]);
        expect(inWs($this->ws, fn () => app(CampaignParts::class)->handle($id)))->toBe(StartOutcome::Filling)
            ->and(campaignSends($this->ws, $id))->toBe(4);
        config(['campaigns.start.budget_seconds' => 600]);
        expect(inWs($this->ws, fn () => app(CampaignParts::class)->handle($id)))->toBe(StartOutcome::Started)
            ->and(campaignSends($this->ws, $id))->toBe(7);

        $row = inWs($this->ws, fn () => Campaign::query()->find($id));
        expect($row->part)->toBe(1)->and($row->part_filling)->toBeFalse()->and($row->remaining_count)->toBe(0)->and($row->next_part_at)->toBeNull()
            ->and(campaignGet($this->owner['headers'], $id)['parts'])->toMatchArray(['current' => 1, 'total' => 1, 'remaining_recipients' => 0]);
        // nothing due any more: a second run does nothing
        expect(inWs($this->ws, fn () => app(CampaignParts::class)->handle($id)))->toBe(StartOutcome::Skipped);
    });

    it('ends a filling part whose recipient rows are gone instead of running again for ever', function (): void {
        Queue::fake([DrainBroadcast::class, ContinueCampaignJob::class]);
        config(['trik.limits.broadcast_daily_cap.default' => 100, 'campaigns.start.single_max' => 3, 'campaigns.start.queue_chunk' => 2, 'campaigns.start.budget_seconds' => 600]);
        campaignSeed($this->ws, 7);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinute()->toIso8601String()])->assertStatus(202);
        $this->travel(2)->minutes();
        expect(campaignStart($this->ws, $id))->toBe(StartOutcome::Started);
        inWs($this->ws, fn () => DB::table('campaigns_pending_recipients')->where('campaign_id', $id)->delete());

        config(['campaigns.start.budget_seconds' => 0]);
        expect(inWs($this->ws, fn () => app(CampaignParts::class)->handle($id)))->toBe(StartOutcome::Started)
            ->and(campaignSends($this->ws, $id))->toBe(2);
        $row = inWs($this->ws, fn () => Campaign::query()->find($id));
        expect($row->part_filling)->toBeFalse()->and($row->remaining_count)->toBe(0)->and($row->next_part_at)->toBeNull();
    });

    it('lets the continue job go on while a day\'s part fills', function (): void {
        Queue::fake([DrainBroadcast::class, ContinueCampaignJob::class]);
        config(['trik.limits.broadcast_daily_cap.default' => 100, 'campaigns.start.single_max' => 3, 'campaigns.start.queue_chunk' => 2, 'campaigns.start.budget_seconds' => 0]);
        campaignSeed($this->ws, 5);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinute()->toIso8601String()])->assertStatus(202);
        $this->travel(2)->minutes();
        config(['campaigns.start.budget_seconds' => 600]);
        expect(campaignStart($this->ws, $id))->toBe(StartOutcome::Started);
        config(['campaigns.start.budget_seconds' => 0]);

        $job = (new ContinueCampaignJob($id))->withFakeQueueInteractions();
        inWs($this->ws, fn () => $job->handle(app(CampaignParts::class)));
        $job->assertReleased(1);
        $job = (new ContinueCampaignJob($id))->withFakeQueueInteractions();
        inWs($this->ws, fn () => $job->handle(app(CampaignParts::class)));
        $job->assertNotReleased();
        expect(campaignSends($this->ws, $id))->toBe(5);
    });

    it('lets the job go on where the time budget stopped', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 2, 'campaigns.start.budget_seconds' => 0, 'campaigns.start.chunk' => 100]);
        campaignSeed($this->ws, 150);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinute()->toIso8601String()])->assertStatus(202);
        $this->travel(2)->minutes();

        $job = (new StartCampaignJob($id))->withFakeQueueInteractions();
        inWs($this->ws, fn () => $job->handle(app(StartCampaign::class)));
        $job->assertReleased(1);
        $job = (new StartCampaignJob($id))->withFakeQueueInteractions();
        inWs($this->ws, fn () => $job->handle(app(StartCampaign::class)));
        $job->assertNotReleased();
        expect(campaignSends($this->ws, $id))->toBe(2)->and(campaignPending($this->ws, $id))->toBe(148);
    });
});

describe('message costs and the budget (#125, #136)', function (): void {
    /** Spend this month, as the cost meter keeps it. */
    function campaignSpent(string $ws, string $category, int $micros): void
    {
        inWs($ws, fn () => DB::table('message_costs_daily')->insert(['workspace_id' => $ws, 'day' => now('Africa/Cairo')->toDateString(),
            'number_id' => (string) Str::uuid(), 'category' => $category, 'source' => 'campaign', 'market' => 'egypt', 'billable' => 1, 'free' => 0, 'free_tier' => 0, 'cost_micros' => $micros]));
    }

    function campaignBudget(array $headers, array $budget): void
    {
        config(['trik.features.reports' => 'all']);
        inboxAs($headers)->putJson('/v1/message-costs/budget', $budget)->assertOk();
    }

    it('estimates the cost by market in the preview, with the budget impact', function (): void {
        campaignOptIns($this->ws, 3);
        inWs($this->ws, fn () => app(ContactConsents::class)->grantPhones(['966501234567'], ConsentPurpose::Marketing, ConsentSource::CsvImport, null, true));
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');

        $e = inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertOk()->assertJsonPath('data.problems', [])->json('data.cost_estimate');
        expect($e)->toMatchArray(['currency' => 'USD', 'category' => 'marketing', 'recipients' => 4, 'free' => 0, 'cost_micros' => 3 * 64400 + 57600, 'budget' => null])
            ->and(collect($e['by_market'])->pluck('recipients', 'market')->all())->toBe(['egypt' => 3, 'saudi_arabia' => 1])
            ->and($e['local_estimate']['currency'])->toBe('EGP');

        campaignBudget($this->owner['headers'], ['monthly_micros' => 200_000, 'hard_stop_marketing' => true]);
        campaignSpent($this->ws, 'utility', 10_000);
        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertOk()
            ->assertJsonPath('data.cost_estimate.budget', ['monthly_micros' => 200_000, 'category_micros' => null, 'spent_micros' => 10_000,
                'remaining_after_micros' => 200_000 - 10_000 - 250_800, 'exceeds' => true, 'hard_stop' => true])
            ->assertJsonPath('data.problems', ['message-budget-reached']);

        // the hard stop refuses the send with a clear code; nothing goes out
        campaignSend($this->owner['headers'], $id)->assertForbidden()->assertJsonPath('code', 'message-budget-reached')
            ->assertJsonPath('scope', 'total')->assertJsonPath('limit_micros', 200_000)->assertJsonPath('estimate_micros', 250_800);
        expect(campaignSentTo())->toBe([]);

        // without the hard stop it only warns
        campaignBudget($this->owner['headers'], ['hard_stop_marketing' => false]);
        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertOk()->assertJsonPath('data.problems', [])
            ->assertJsonPath('data.cost_estimate.budget.exceeds', true)->assertJsonPath('data.cost_estimate.budget.hard_stop', false);
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
    });

    it('never blocks utility campaigns', function (): void {
        inWs($this->ws, fn () => app(ContactConsents::class)->grantPhones(['201200000001'], ConsentPurpose::Utility, ConsentSource::CsvImport, null, true));
        campaignBudget($this->owner['headers'], ['monthly_micros' => 0, 'hard_stop_marketing' => true]);
        $id = campaignCreate($this->owner['headers'], $this->number->id, 'order_update')->json('data.id');
        inboxAs($this->owner['headers'])->postJson("/v1/campaigns/{$id}/preview")->assertOk()->assertJsonPath('data.problems', [])
            ->assertJsonPath('data.cost_estimate.category', 'utility');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
    });

    it('fails a scheduled marketing campaign whose start finds the budget spent', function (): void {
        campaignOptIns($this->ws, 2);
        campaignBudget($this->owner['headers'], ['monthly_micros' => 1_000_000, 'hard_stop_marketing' => true]);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id, ['schedule_at' => now()->addMinutes(5)->toIso8601String()])->assertStatus(202);
        campaignSpent($this->ws, 'marketing', 1_000_000);
        $this->travel(6)->minutes();

        expect(inWs($this->ws, fn () => app(StartCampaign::class)->handle($id)))->toBe(StartOutcome::Failed);
        $c = campaignGet($this->owner['headers'], $id);
        expect($c['status'])->toBe('failed')->and($c['failure']['code'])->toBe('message-budget-reached')->and(campaignSends($this->ws, $id))->toBe(0);
    });

    it('stops the remaining parts once the marketing cap is reached', function (): void {
        config(['trik.limits.broadcast_daily_cap.default' => 2, 'sanctum.expiration' => null]);
        campaignOptIns($this->ws, 4);
        campaignBudget($this->owner['headers'], ['categories' => ['marketing' => 500_000], 'hard_stop_marketing' => true]);
        $id = campaignCreate($this->owner['headers'], $this->number->id)->json('data.id');
        campaignSend($this->owner['headers'], $id)->assertStatus(202);
        campaignSpent($this->ws, 'marketing', 500_000);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));

        expect(inWs($this->ws, fn () => app(CampaignParts::class)->handle($id)))->toBe(StartOutcome::Failed);
        $c = campaignGet($this->owner['headers'], $id);
        expect($c['failure']['code'])->toBe('message-budget-reached')->and($c['parts']['remaining_recipients'])->toBe(0)
            ->and(campaignSends($this->ws, $id))->toBe(2)->and(campaignPending($this->ws, $id))->toBe(0);
    });
});
