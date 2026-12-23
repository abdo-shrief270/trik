<?php

declare(strict_types=1);

use App\Support\Cache\Durable;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Modules\WhatsApp\Infrastructure\Models\Onboarding;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Domain\WorkspaceRole;

/* In-app onboarding (#48, #330): start, complete, every failure code, CSRF state, idempotency, tenancy, permissions. */

beforeEach(function (): void {
    Notification::fake();
    Http::preventStrayRequests();
    $this->owner = ownerWithWorkspace('Nour Store');
    $this->ws = $this->owner['workspace'];
});

function obPost(array $headers, string $url, array $body = [], ?string $key = null): TestResponse
{
    return inboxAs($headers)->withHeader('Idempotency-Key', $key ?? (string) str()->uuid())->postJson($url, $body);
}

function obAudits(string $ws, string $action): int
{
    return inWs($ws, fn (): int => Catalog::table('workspaces_audit_events')->where('workspace_id', $ws)->where('action', $action)->count());
}

/** @return array{id: string, state: string} */
function obStart(array $headers, array $body = []): array
{
    $r = obPost($headers, '/v1/whatsapp/onboarding', $body)->assertCreated();

    return ['id' => $r->json('data.id'), 'state' => $r->json('data.state')];
}

it('connects a number through the Fake signup: ids and token stored, token encrypted, webhook verified, health read, audited', function (): void {
    $start = obPost($this->owner['headers'], '/v1/whatsapp/onboarding')->assertCreated();
    expect($start->json('data.provider'))->toBe('fake')
        ->and($start->json('data.status'))->toBe('pending')
        ->and($start->json('data.launch.kind'))->toBe('instant')
        ->and(strlen($start->json('data.state')))->toBe(48);

    $done = obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$start->json('data.id')}/complete", ['state' => $start->json('data.state'), 'phone' => '+201001234567'])
        ->assertCreated();
    $number = $done->json('data.number');
    expect($done->json('data.onboarding.status'))->toBe('completed')
        ->and($done->json('data.onboarding.number_id'))->toBe($number['id'])
        ->and($number['external_id'])->toBe('fake-201001234567')
        ->and($number['test'])->toBeFalse()
        ->and($number['webhook_verified_at'])->not->toBeNull()
        ->and($number['health']['quality_rating'])->toBe('GREEN')
        ->and($number['health']['messaging_tier'])->toBe('TIER_UNLIMITED')
        ->and($number)->not->toHaveKey('credentials');

    $raw = inWs($this->ws, fn () => DB::table('whatsapp_numbers')->where('id', $number['id'])->first());
    expect($raw->credentials)->not->toContain('fake-')->and($raw->waba_id)->toStartWith('fake-waba-');
    expect(inWs($this->ws, fn () => DB::table('whatsapp_onboardings')->value('state_hash')))->toBe(hash('sha256', $start->json('data.state')));
    expect(obAudits($this->ws, 'whatsapp.number_connected'))->toBe(1);

    // completing again (a retry, a double click) gives the same number
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$start->json('data.id')}/complete", ['state' => $start->json('data.state')])
        ->assertOk()->assertJsonPath('data.number.id', $number['id']);
    inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/onboarding/{$start->json('data.id')}")->assertOk()->assertJsonPath('data.status', 'completed');
});

it('answers every failure with its stable code and closes the onboarding', function (string $outcome, int $status, string $code): void {
    $s = obStart($this->owner['headers']);

    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state'], 'outcome' => $outcome])
        ->assertStatus($status)->assertJsonPath('code', $code);

    expect(inWs($this->ws, fn () => Onboarding::query()->find($s['id'])))->status->toBe('failed')->failure_code->toBe($code);
    expect(obAudits($this->ws, 'whatsapp.onboarding_failed'))->toBe(1);
    // a failed onboarding stays failed
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state']])
        ->assertConflict()->assertJsonPath('code', 'onboarding-closed')->assertJsonPath('failure_code', $code);
})->with([
    'cancelled in the window' => ['cancelled', 409, 'onboarding-cancelled'],
    'rejected by Meta' => ['rejected', 422, 'onboarding-rejected'],
    'number on WhatsApp elsewhere' => ['number_registered', 409, 'number-registered-elsewhere'],
    'invalid code' => ['token_invalid', 422, 'onboarding-token-invalid'],
]);

it('stays pending while another request connects the same number, then completes', function (): void {
    $s = obStart($this->owner['headers']);
    $body = ['state' => $s['state'], 'phone' => '+201001234567'];
    $held = Durable::store()->getStore()->lock('whatsapp-connect:fake:'.hash('sha256', 'fake-201001234567'), 60);
    expect($held->get())->toBeTrue();
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", $body)->assertConflict()->assertJsonPath('code', 'number-connect-in-progress');
    expect(inWs($this->ws, fn () => Onboarding::query()->find($s['id'])->status))->toBe('pending')
        ->and(obAudits($this->ws, 'whatsapp.onboarding_failed'))->toBe(0);
    $held->release();

    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", $body)->assertCreated();
});

it('takes a cancel from the browser, and refuses a late completion', function (): void {
    $s = obStart($this->owner['headers']);
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state'], 'error' => 'cancelled'])
        ->assertConflict()->assertJsonPath('code', 'onboarding-cancelled');

    $late = obStart($this->owner['headers']);
    $this->travel(61)->minutes();
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$late['id']}/complete", ['state' => $late['state']])
        ->assertStatus(410)->assertJsonPath('code', 'onboarding-expired');
});

it('refuses a forged or missing state and changes nothing (CSRF)', function (): void {
    $s = obStart($this->owner['headers']);

    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => str_repeat('x', 48)])
        ->assertForbidden()->assertJsonPath('code', 'onboarding-state-invalid');
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", [])->assertUnprocessable();
    expect(inWs($this->ws, fn () => Onboarding::query()->find($s['id'])->status))->toBe('pending');

    // the right state still works afterwards
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state']])->assertCreated();
});

it('binds the state to the person who started the signup', function (): void {
    $s = obStart($this->owner['headers']);
    $admin = teammate($this->ws, WorkspaceRole::Admin);

    obPost($admin['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state']])
        ->assertForbidden()->assertJsonPath('code', 'onboarding-state-invalid');
    expect(inWs($this->ws, fn () => Onboarding::query()->find($s['id'])->status))->toBe('pending');
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state']])->assertCreated();
});

it('keeps onboardings inside their workspace (IDOR), even with the right state', function (): void {
    $s = obStart($this->owner['headers']);
    $other = ownerWithWorkspace('Other');

    inboxAs($other['headers'])->getJson("/v1/whatsapp/onboarding/{$s['id']}")->assertNotFound();
    obPost($other['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state']])->assertNotFound();
    expect(inWs($this->ws, fn () => Onboarding::query()->find($s['id'])->status))->toBe('pending');
});

it('needs whatsapp.numbers.manage, the feature and an idempotency key', function (): void {
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $s = obStart($this->owner['headers']);

    obPost($agent['headers'], '/v1/whatsapp/onboarding')->assertForbidden();
    obPost($agent['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state']])->assertForbidden();
    inboxAs($agent['headers'])->getJson("/v1/whatsapp/onboarding/{$s['id']}")->assertForbidden();
    inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/onboarding')->assertStatus(400)->assertJsonPath('code', 'idempotency-key-required');
    // a seller can't pick the lab provider
    obPost($this->owner['headers'], '/v1/whatsapp/onboarding', ['provider' => 'lab'])->assertUnprocessable();

    config(['trik.features.whatsapp_onboarding' => 'none']);
    obPost($this->owner['headers'], '/v1/whatsapp/onboarding')->assertNotFound();
});

it('refuses a number connected in another workspace', function (): void {
    $other = ownerWithWorkspace('Other');
    $o = obStart($other['headers']);
    obPost($other['headers'], "/v1/whatsapp/onboarding/{$o['id']}/complete", ['state' => $o['state'], 'phone' => '201009998887'])->assertCreated();

    $s = obStart($this->owner['headers']);
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state'], 'phone' => '201009998887'])
        ->assertConflict()->assertJsonPath('code', 'number-connected-elsewhere');
});

it('keeps to the plan\'s numbers (402) and Trik\'s ceiling (409); the test number doesn\'t count', function (): void {
    config(['trik.features.billing' => 'all']);
    inboxAs($this->owner['headers'])->getJson('/v1/billing/subscription')->assertOk(); // the trial: Growth, 2 numbers
    obPost($this->owner['headers'], '/v1/whatsapp/test-number')->assertCreated();
    foreach (['201000000001', '201000000002'] as $phone) {
        $s = obStart($this->owner['headers']);
        obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state'], 'phone' => $phone])->assertCreated();
    }

    obPost($this->owner['headers'], '/v1/whatsapp/onboarding')->assertStatus(402)
        ->assertJsonPath('code', 'plan-number-limit')->assertJsonPath('limit', 2)->assertJsonPath('plan', 'growth');
    inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/numbers', ['provider' => 'fake', 'external_id' => 'fake-3', 'credentials' => ['api_key' => 'x']])
        ->assertStatus(402)->assertJsonPath('code', 'plan-number-limit');
    inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/numbers')->assertJsonPath('meta.limit', ['used' => 2, 'limit' => 2, 'plan' => 'growth', 'source' => 'plan']);

    config(['trik.features.billing' => 'none', 'whatsapp.max_numbers' => 2]);
    obPost($this->owner['headers'], '/v1/whatsapp/onboarding')->assertConflict()->assertJsonPath('code', 'number-limit');
});

it('connects through 360dialog\'s integrated onboarding with the partner API, and refuses a channel of another client', function (): void {
    config(['whatsapp.providers.360dialog.partner_id' => 'TRIKPARTNER', 'whatsapp.providers.360dialog.partner_api_key' => 'partner-key']);
    Http::fake([
        'hub.360dialog.io/api/v2/partners/TRIKPARTNER/channels/ch-1/api_keys' => Http::response(['api_key' => 'channel-key-1', 'address' => 'https://waba-v2.360dialog.io'], 201),
        'hub.360dialog.io/api/v2/partners/TRIKPARTNER/channels*' => Http::response(['partner_channels' => [
            ['id' => 'ch-1', 'client' => ['id' => 'client-1'], 'status' => 'running', 'waba_account' => ['id' => '1234567890'], 'setup_info' => ['phone_number' => '+20 100 222 3333']],
        ]]),
        'waba-v2.360dialog.io/v1/configs/webhook' => Http::response(['url' => 'set']),
    ]);

    $start = obPost($this->owner['headers'], '/v1/whatsapp/onboarding', ['provider' => '360dialog'])->assertCreated();
    $url = $start->json('data.launch.url');
    expect($start->json('data.launch.kind'))->toBe('redirect')
        ->and($url)->toStartWith('https://hub.360dialog.com/dashboard/app/TRIKPARTNER/permissions?redirect_url=')
        ->and(urldecode($url))->toContain('onboarding='.$start->json('data.id'))->toContain('state='.$start->json('data.state'));

    $other = obStart($this->owner['headers'], ['provider' => '360dialog']);
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$other['id']}/complete", ['state' => $other['state'], 'client_id' => 'client-2', 'channel_id' => 'ch-1'])
        ->assertUnprocessable()->assertJsonPath('code', 'onboarding-rejected');

    $done = obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$start->json('data.id')}/complete", ['state' => $start->json('data.state'), 'client_id' => 'client-1', 'channel_id' => 'ch-1'])
        ->assertCreated();
    expect($done->json('data.number'))->toMatchArray(['provider' => '360dialog', 'external_id' => 'ch-1', 'waba_id' => '1234567890', 'display_phone_number' => '+20 100 222 3333']);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/api_keys') && $r->header('x-api-key') === ['partner-key']);
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://waba-v2.360dialog.io/v1/configs/webhook' && $r->header('D360-API-KEY') === ['channel-key-1']);
    $creds = inWs($this->ws, fn () => WhatsAppNumber::query()->find($done->json('data.number.id'))->credentials);
    expect($creds['api_key'])->toBe('channel-key-1');
});

it('refuses a 360dialog channel connected in another workspace before asking 360dialog for a key (no takeover)', function (): void {
    config(['whatsapp.providers.360dialog.partner_id' => 'TRIKPARTNER', 'whatsapp.providers.360dialog.partner_api_key' => 'partner-key']);
    Http::fake(['*' => Http::response(['partner_channels' => [['id' => 'ch-9', 'client' => ['id' => 'client-9'], 'status' => 'running']]])]);
    $other = ownerWithWorkspace('Other');
    inWs($other['workspace'], fn () => WhatsAppNumber::query()->create(['provider' => '360dialog', 'external_id' => 'ch-9', 'credentials' => ['api_key' => 'theirs'], 'status' => 'active']));

    $s = obStart($this->owner['headers'], ['provider' => '360dialog']);
    obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state'], 'client_id' => 'client-9', 'channel_id' => 'ch-9'])
        ->assertConflict()->assertJsonPath('code', 'number-connected-elsewhere')->assertJsonMissingPath('workspace_id');

    Http::assertNothingSent();
    expect(inWs($other['workspace'], fn () => WhatsAppNumber::query()->where('external_id', 'ch-9')->first()->credentials['api_key']))->toBe('theirs');
});

it('answers 503 while the provider has no partner or app credentials', function (): void {
    obPost($this->owner['headers'], '/v1/whatsapp/onboarding', ['provider' => '360dialog'])->assertStatus(503)->assertJsonPath('code', 'onboarding-unavailable');
    obPost($this->owner['headers'], '/v1/whatsapp/onboarding', ['provider' => 'meta_cloud'])->assertStatus(503)->assertJsonPath('code', 'onboarding-unavailable');
});

describe('Meta Embedded Signup', function (): void {
    beforeEach(function (): void {
        config([
            'whatsapp.providers.meta_cloud.app_id' => '555000111',
            'whatsapp.providers.meta_cloud.app_secret' => 'app-secret',
            'whatsapp.providers.meta_cloud.embedded_signup_config_id' => '777000',
        ]);
    });

    function metaFake(array $overrides = []): void
    {
        Http::fake([
            'graph.facebook.com/v24.0/oauth/access_token*' => Http::response(['access_token' => 'biz-token', 'token_type' => 'bearer']),
            'graph.facebook.com/v24.0/44440000/phone_numbers*' => Http::response(['data' => [['id' => '99990000', 'display_phone_number' => '+20 100 444 5555']]]),
            'graph.facebook.com/v24.0/44440000/subscribed_apps' => Http::response(['success' => true]),
            'graph.facebook.com/v24.0/99990000/register' => Http::response(['success' => true]),
            'graph.facebook.com/v24.0/99990000*' => Http::response(['display_phone_number' => '+20 100 444 5555', 'verified_name' => 'Nour', 'quality_rating' => 'GREEN', 'messaging_limit_tier' => 'TIER_10K', 'throughput' => ['level' => 'STANDARD'], 'name_status' => 'APPROVED', 'status' => 'CONNECTED']),
            ...$overrides, // same keys: replaced in place, so the order (first match wins) stays
        ]);
    }

    it('exchanges the code, checks the number is the WABA\'s, subscribes and registers it', function (): void {
        metaFake();
        $start = obPost($this->owner['headers'], '/v1/whatsapp/onboarding', ['provider' => 'meta_cloud'])->assertCreated();
        expect($start->json('data.launch.kind'))->toBe('embedded_signup')
            ->and($start->json('data.launch.config'))->toMatchArray(['app_id' => '555000111', 'config_id' => '777000', 'state' => $start->json('data.state')])
            ->and(json_encode($start->json()))->not->toContain('app-secret');

        $done = obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$start->json('data.id')}/complete", [
            'state' => $start->json('data.state'), 'code' => 'AQB-code', 'waba_id' => '44440000', 'phone_number_id' => '99990000',
        ])->assertCreated();
        expect($done->json('data.number'))->toMatchArray(['provider' => 'meta_cloud', 'external_id' => '99990000', 'waba_id' => '44440000', 'verified_name' => 'Nour'])
            ->and($done->json('data.number.health.messaging_tier'))->toBe('TIER_10K');
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/oauth/access_token') && $r->method() === 'POST'
            && $r->isForm() && $r['client_secret'] === 'app-secret' && $r['code'] === 'AQB-code');
        // the app secret never travels in a URL
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'app-secret'));
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/99990000/register') && preg_match('/^\d{6}$/', (string) $r['pin']) === 1 && $r->header('Authorization') === ['Bearer biz-token']);
        $creds = inWs($this->ws, fn () => WhatsAppNumber::query()->find($done->json('data.number.id'))->credentials);
        expect($creds['access_token'])->toBe('biz-token')->and($creds['pin'])->toMatch('/^\d{6}$/');
    });

    it('refuses a phone number id that isn\'t in the signed-up WABA (forged field)', function (): void {
        metaFake();
        $s = obStart($this->owner['headers'], ['provider' => 'meta_cloud']);
        obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state'], 'code' => 'c', 'waba_id' => '44440000', 'phone_number_id' => '12345678'])
            ->assertUnprocessable()->assertJsonPath('code', 'onboarding-rejected');
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), '/register'));
    });

    it('maps an invalid or used code', function (): void {
        metaFake(['graph.facebook.com/v24.0/oauth/access_token*' => Http::response(['error' => ['message' => 'Invalid verification code format.', 'type' => 'OAuthException', 'code' => 100]], 400)]);
        $s = obStart($this->owner['headers'], ['provider' => 'meta_cloud']);
        obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state'], 'code' => 'bad', 'waba_id' => '44440000', 'phone_number_id' => '99990000'])
            ->assertUnprocessable()->assertJsonPath('code', 'onboarding-token-invalid');
    });

    it('maps a number registered elsewhere (a PIN on another account)', function (): void {
        metaFake(['graph.facebook.com/v24.0/99990000/register' => Http::response(['error' => ['message' => 'Two step verification PIN Mismatch', 'code' => 133005]], 400)]);
        $s = obStart($this->owner['headers'], ['provider' => 'meta_cloud']);
        obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state'], 'code' => 'c', 'waba_id' => '44440000', 'phone_number_id' => '99990000'])
            ->assertConflict()->assertJsonPath('code', 'number-registered-elsewhere');
    });

    it('asks Meta outside any database transaction, one completion at a time', function (): void {
        $baseline = inWs($this->ws, fn (): int => DB::transactionLevel());
        $levels = [];
        $answer = function (array $body) use (&$levels): Closure {
            return function () use ($body, &$levels) {
                $levels[] = DB::transactionLevel();

                return Http::response($body);
            };
        };
        Http::fake([
            'graph.facebook.com/v24.0/oauth/access_token*' => $answer(['access_token' => 'biz-token', 'token_type' => 'bearer']),
            'graph.facebook.com/v24.0/44440000/phone_numbers*' => $answer(['data' => [['id' => '99990000', 'display_phone_number' => '+20 100 444 5555']]]),
            'graph.facebook.com/v24.0/44440000/subscribed_apps' => $answer(['success' => true]),
            'graph.facebook.com/v24.0/99990000/register' => $answer(['success' => true]),
            'graph.facebook.com/v24.0/99990000*' => $answer(['display_phone_number' => '+20 100 444 5555', 'verified_name' => 'Nour', 'quality_rating' => 'GREEN', 'messaging_limit_tier' => 'TIER_1K', 'status' => 'CONNECTED']),
        ]);
        $s = obStart($this->owner['headers'], ['provider' => 'meta_cloud']);
        $body = ['state' => $s['state'], 'code' => 'AQB-code', 'waba_id' => '44440000', 'phone_number_id' => '99990000'];

        // another request completing the same signup holds its lock: refused, Meta not asked
        $held = Durable::store()->getStore()->lock('whatsapp-onboarding:'.$s['id'], 120);
        expect($held->get())->toBeTrue();
        obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", $body)->assertConflict()->assertJsonPath('code', 'onboarding-in-progress');
        expect($levels)->toBe([]);
        $held->release();

        obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", $body)->assertCreated();
        expect($levels)->not->toBeEmpty()
            ->and(array_values(array_unique($levels)))->toBe([$baseline]);
        expect(inWs($this->ws, fn () => Onboarding::query()->find($s['id'])->status))->toBe('completed');
    });

    it('keeps the onboarding pending when Meta is down (503, retry)', function (): void {
        metaFake(['graph.facebook.com/v24.0/oauth/access_token*' => Http::response(['error' => ['message' => 'down', 'code' => 2]], 503)]);
        $s = obStart($this->owner['headers'], ['provider' => 'meta_cloud']);
        obPost($this->owner['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state'], 'code' => 'c', 'waba_id' => '44440000', 'phone_number_id' => '99990000'])
            ->assertStatus(503)->assertJsonPath('code', 'onboarding-provider-unavailable')->assertHeader('Retry-After', '30');
        expect(inWs($this->ws, fn () => Onboarding::query()->find($s['id'])->status))->toBe('pending');
    });
});

it('keeps onboardings and numbers on the workspace\'s shard', function (): void {
    useSecondShard();
    config(['shards.placement' => 2]);
    try {
        $o2 = ownerWithWorkspace('Shard Two');
        expect(shardOf($o2['workspace'])->getName())->toBe('shard_2');
        $s = obStart($o2['headers']);
        $id = obPost($o2['headers'], "/v1/whatsapp/onboarding/{$s['id']}/complete", ['state' => $s['state'], 'phone' => '201007770000'])->assertCreated()->json('data.number.id');
        inWs($o2['workspace'], function () use ($s, $id): void {
            expect(DB::connection()->getName())->toBe('shard_2')
                ->and(DB::table('whatsapp_onboardings')->where('id', $s['id'])->exists())->toBeTrue()
                ->and(DB::table('whatsapp_numbers')->where('id', $id)->value('webhook_verified_at'))->not->toBeNull();
        });
        // the other workspace (shard 1) can't see it
        inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/onboarding/{$s['id']}")->assertNotFound();
    } finally {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    }
});
