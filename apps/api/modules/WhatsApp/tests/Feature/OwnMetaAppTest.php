<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Modules\WhatsApp\Application\ConnectedNumber;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\ReleaseMetaCallback;
use Modules\WhatsApp\Application\OwnMetaApp;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Console\MaintainCommand;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\MetaApp;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Domain\WorkspaceRole;

/* A number on the seller's own Meta app: connected, receiving, replaced, moved, gone; and never another seller's. */

const OWN_SECRET = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
const OWN_TOKEN = 'EAABsellerSystemUserToken0001';

beforeEach(function (): void {
    config([
        'whatsapp.providers.meta_cloud.app_secret' => 'trik-app-secret', 'whatsapp.providers.meta_cloud.webhook_verify_token' => 'trik-verify',
        'whatsapp.webhook_base_url' => 'https://api.trik.test',
    ]);
    Http::preventStrayRequests();
    $this->meta = ownMeta();
    $this->owner = ownerWithWorkspace('Nour Store');
    $this->ws = $this->owner['workspace'];
});

/**
 * Meta's Graph API for one seller: what each path answers can be changed through the returned object.
 */
function ownMeta(array $changes = []): stdClass
{
    $meta = (object) [
        'secrets' => ['4440001' => OWN_SECRET],
        'debug' => ['app_id' => '4440001', 'is_valid' => true, 'expires_at' => 0, 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging', 'public_profile']],
        'wabas' => ['7770001' => [['id' => '5550001', 'display_phone_number' => '+20 100 000 0001'], ['id' => '5550002', 'display_phone_number' => '+20 100 000 0002']]],
        'platform' => 'CLOUD_API',
        'register' => null,
        'app_callback' => null, // the app's own address, set before Trik
        'app_fields' => ['messages'],
        'subscriptions' => true,
        'override' => true,
        'down' => false,
        'overrides' => [],
        ...$changes,
    ];
    $error = fn (int $status, int $code, string $message = 'no'): mixed => Http::response(['error' => ['code' => $code, 'message' => $message]], $status);

    Http::fake(['graph.facebook.com/*' => function (Request $r) use ($meta, $error): mixed {
        if ($meta->down) {
            throw new ConnectionException('cURL error 28 for '.$r->url());
        }
        $path = (string) preg_replace('#^/v\d+\.\d+#', '', (string) parse_url($r->url(), PHP_URL_PATH));
        $token = substr($r->header('Authorization')[0] ?? '', 7);
        [$app, $secret] = str_contains($token, '|') ? explode('|', $token, 2) : [null, null];
        if ($app !== null && ($meta->secrets[$app] ?? null) !== $secret) {
            return $error(400, 190, "Invalid app token {$token}");
        }

        return match (true) {
            preg_match('#^/444\d+$#', $path) === 1 => Http::response(['id' => ltrim($path, '/')]),
            $path === '/debug_token' => $meta->debug === null ? $error(400, 100, 'did not match the Viewing App') : Http::response(['data' => $meta->debug]),
            str_ends_with($path, '/phone_numbers') => isset($meta->wabas[explode('/', $path)[1]]) ? Http::response(['data' => $meta->wabas[explode('/', $path)[1]]]) : $error(400, 100, 'Malformed access token '.$token),
            str_ends_with($path, '/register') => $meta->register === null ? Http::response(['success' => true]) : $error(400, $meta->register),
            str_ends_with($path, '/subscriptions') && $r->method() === 'GET' => Http::response(['data' => $meta->app_callback === null ? [] : [['object' => 'whatsapp_business_account', 'callback_url' => $meta->app_callback, 'fields' => array_map(fn ($f) => ['name' => $f, 'version' => 'v24.0'], $meta->app_fields)]]]),
            str_ends_with($path, '/subscriptions') => $meta->subscriptions ? Http::response(['success' => true]) : $error(400, 100),
            str_ends_with($path, '/subscribed_apps') && $r->method() === 'GET' => Http::response(['data' => array_map(fn ($u) => ['override_callback_uri' => $u], $meta->overrides)]),
            str_ends_with($path, '/subscribed_apps') => $meta->override ? Http::response(['success' => true]) : $error(400, 100),
            str_ends_with($path, '/messages') => Http::response(['messages' => [['id' => 'wamid.OUT1']]]),
            preg_match('#^/555\d+$#', $path) === 1 => Http::response(['id' => ltrim($path, '/'), 'platform_type' => $meta->platform, 'display_phone_number' => $path === '/5550002' ? '+20 100 000 0002' : '+20 100 000 0001', 'verified_name' => 'Nour', 'status' => 'CONNECTED']),
            default => $error(404, 803),
        };
    }]);

    return $meta;
}

function ownBody(array $credentials = [], array $top = []): array
{
    return ['provider' => 'meta_cloud', 'external_id' => '5550001', 'waba_id' => '7770001', ...$top,
        'credentials' => ['app_id' => '4440001', 'app_secret' => OWN_SECRET, 'access_token' => OWN_TOKEN, ...$credentials]];
}

function ownConnect(array $headers, array $credentials = [], array $top = []): array
{
    return inboxAs($headers)->postJson('/v1/whatsapp/numbers', ownBody($credentials, $top))->assertCreated()->json('data');
}

/** A delivery signed with $secret, sent the way Meta sends it. */
function ownDeliver(string $url, array $payload, string $secret): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    app('auth')->forgetGuards();

    return test()->flushHeaders()->call('POST', (string) parse_url($url, PHP_URL_PATH), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
    ], $body);
}

function ownHandshake(string $url, ?string $token): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->get(parse_url($url, PHP_URL_PATH).'?hub.mode=subscribe&hub.challenge=1158201444&hub.verify_token='.urlencode((string) $token));
}

/** @return list<string> */
function ownMessages(string $ws): array
{
    return inWs($ws, fn () => Message::query()->where('direction', 'in')->orderBy('provider_message_id')->pluck('provider_message_id')->all());
}

it('was broken: a number connected by hand sends, but a reply signed by the seller\'s app is refused; Trik says what is missing', function (): void {
    $number = inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/numbers', [
        'provider' => 'meta_cloud', 'external_id' => '5550001', 'waba_id' => '7770001', 'credentials' => ['access_token' => OWN_TOKEN],
    ])->assertCreated()->json('data');
    expect($number['own_app'])->toBeNull()->and($number['needs_own_app'])->toBeTrue()->and($number['webhook_url'])->toEndWith('/webhooks/whatsapp/meta_cloud');
    ownDeliver($number['webhook_url'], CloudApi::inboundText('5550001', 'wamid.OWN1'), OWN_SECRET)->assertUnauthorized();
    expect(ownMessages($this->ws))->toBe([]);

    // it keeps sending
    inWs($this->ws, fn () => app(SendMessage::class)->handle(WhatsAppNumber::query()->findOrFail($number['id']), PhoneNumber::fromString('01012345678'), new TextMessage('hi')));
    Http::assertSent(fn (Request $r): bool => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/5550001/messages') && ! str_contains($r->url(), 'appsecret_proof'));
    inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/numbers/{$number['id']}/health")->assertOk()->assertJsonPath('data.needs_own_app', true);

    // one form fixes it: the token is kept, only the app's two values are asked for
    $fixed = inboxAs($this->owner['headers'])->putJson("/v1/whatsapp/numbers/{$number['id']}/own-app", ['app_id' => '4440001', 'app_secret' => OWN_SECRET])->assertOk()->json('data');
    expect($fixed['id'])->toBe($number['id'])->and($fixed['needs_own_app'])->toBeFalse()->and($fixed['own_app']['state'])->toBe('waiting');
    ownDeliver($fixed['webhook_url'], CloudApi::inboundText('5550001', 'wamid.OWN1'), OWN_SECRET)->assertOk();
    expect(ownMessages($this->ws))->toBe(['wamid.OWN1']);
});

it('says nothing is missing for a number on Trik\'s app that received, or came through Trik\'s signup, or where the feature is off', function (): void {
    $id = inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/numbers', ['provider' => 'meta_cloud', 'external_id' => '5550001', 'waba_id' => '7770001', 'credentials' => ['access_token' => OWN_TOKEN]])->json('data.id');
    $needs = fn () => inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/numbers')->assertOk()->json('data.0.needs_own_app');
    expect($needs())->toBeTrue();

    config(['trik.features.own_meta_app' => 'none']);
    expect($needs())->toBeFalse();
    config(['trik.features.own_meta_app' => 'all']);

    inWs($this->ws, fn () => DB::table('whatsapp_onboardings')->insert(['id' => (string) str()->uuid7(), 'workspace_id' => $this->ws, 'provider' => 'meta_cloud', 'state_hash' => str_repeat('0', 64), 'status' => 'completed', 'number_id' => $id, 'expires_at' => now()]));
    expect($needs())->toBeFalse();
    inWs($this->ws, fn () => DB::table('whatsapp_onboardings')->delete());
    expect($needs())->toBeTrue();

    ownDeliver('/webhooks/whatsapp/meta_cloud', CloudApi::inboundText('5550001', 'wamid.T1'), 'trik-app-secret')->assertOk();
    expect($needs())->toBeFalse();
});

it('connects, checks with Meta, sets the callback itself, and turns green with the first signed message', function (): void {
    $number = ownConnect($this->owner['headers']);
    $url = $number['own_app']['callback_url'];
    expect($url)->toMatch('#^https://api\.trik\.test/webhooks/whatsapp/meta_app/[0-9a-f-]{36}$#')->and(strlen($url))->toBeLessThan(200)
        ->and($number['webhook_url'])->toBe($url)
        ->and($number['own_app'])->toMatchArray(['app_id' => '4440001', 'state' => 'waiting', 'callback' => 'automatic', 'callback_error' => null, 'verified_at' => null, 'token_expires_at' => null])
        ->and(strlen($number['verify_token']))->toBe(40);

    // every call to Meta carries the proof, and the app is subscribed before its address is set for the account
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/7770001/subscribed_apps') && $r['appsecret_proof'] === hash_hmac('sha256', OWN_TOKEN, OWN_SECRET)
        && ($r['override_callback_uri'] ?? null) === $url && $r['verify_token'] === $number['verify_token']);
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/4440001/subscriptions') && $r['callback_url'] === $url && str_contains($r['fields'], 'messages'));

    ownHandshake($url, $number['verify_token'])->assertOk()->assertSeeText('1158201444')->assertHeader('X-Content-Type-Options', 'nosniff');
    ownDeliver($url, CloudApi::inboundText('5550001', 'wamid.OWN1'), OWN_SECRET)->assertOk();
    expect(ownMessages($this->ws))->toBe(['wamid.OWN1']);

    $listed = inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/numbers')->assertOk()->json('data.0');
    expect($listed['own_app']['state'])->toBe('receiving')->and($listed['own_app']['callback_confirmed_at'])->not->toBeNull()->and($listed)->not->toHaveKey('verify_token');
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'whatsapp.number_connected')->count()))->toBe(1);
});

it('takes button taps, delivery receipts and the account\'s events at the seller\'s address', function (): void {
    $number = ownConnect($this->owner['headers']);
    $url = $number['webhook_url'];
    // the account's own news doesn't prove messages arrive
    ownDeliver($url, ['object' => 'whatsapp_business_account', 'entry' => [['id' => '7770001', 'changes' => [['field' => 'account_update', 'value' => ['event' => 'ACCOUNT_RESTRICTION', 'phone_number' => '201000000001']]]]]], OWN_SECRET)->assertOk();
    expect(inWs($this->ws, fn () => WhatsAppNumber::query()->findOrFail($number['id'])))->account_status->toBe('RESTRICTED')->own_app_verified_at->toBeNull();

    $sent = inWs($this->ws, fn () => app(SendMessage::class)->handle(WhatsAppNumber::query()->findOrFail($number['id']), PhoneNumber::fromString('01012345678'), new TextMessage('hi')));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/5550001/messages?appsecret_proof='.hash_hmac('sha256', OWN_TOKEN, OWN_SECRET)));
    ownDeliver($url, CloudApi::status('wamid.OUT1', 'read', '5550001'), OWN_SECRET)->assertOk();
    expect(inWs($this->ws, fn () => $sent->fresh()->status->value))->toBe('read');
});

it('refuses another app\'s signature, Trik\'s own included, and an unsigned call', function (): void {
    $url = ownConnect($this->owner['headers'])['webhook_url'];
    $payload = CloudApi::inboundText('5550001', 'wamid.X');

    ownDeliver($url, $payload, 'trik-app-secret')->assertUnauthorized()->assertJsonPath('code', 'invalid-signature');
    ownDeliver($url, $payload, '')->assertUnauthorized();
    test()->flushHeaders()->postJson((string) parse_url($url, PHP_URL_PATH), $payload)->assertUnauthorized();
    // and the seller's secret opens nothing at Trik's shared address
    ownDeliver('/webhooks/whatsapp/meta_cloud', $payload, OWN_SECRET)->assertUnauthorized();
    expect(ownMessages($this->ws))->toBe([]);
});

it('never delivers one seller\'s app for another seller\'s number or account, though the payload names it', function (): void {
    $mine = ownConnect($this->owner['headers']);
    // a second seller, with their own app and number
    $this->meta->secrets['4440002'] = str_repeat('f', 32);
    $this->meta->wabas['7770009'] = [['id' => '5550009', 'display_phone_number' => '+20 100 000 0009']];
    $this->meta->debug['app_id'] = '4440002';
    $other = ownerWithWorkspace('Other');
    $theirs = ownConnect($other['headers'], ['app_id' => '4440002', 'app_secret' => str_repeat('f', 32), 'access_token' => 'EAABtheirOwnTokenOfTheirs'], ['external_id' => '5550009', 'waba_id' => '7770009']);
    // and a third, on Trik's app
    $trik = ownerWithWorkspace('On Trik');
    inWs($trik['workspace'], fn () => WhatsAppNumber::query()->create(['provider' => 'meta_cloud', 'external_id' => '5550033', 'waba_id' => '7770033', 'credentials' => ['access_token' => 't'], 'status' => 'active']));

    $forged = CloudApi::inboundText('5550009', 'wamid.FORGED1');
    $forged['entry'][] = CloudApi::inboundText('5550033', 'wamid.FORGED2')['entry'][0];
    $forged['entry'][] = ['id' => '7770009', 'changes' => [['field' => 'account_update', 'value' => ['event' => 'DISABLED_UPDATE']]]];
    $forged['entry'][] = ['id' => '7770033', 'changes' => [['field' => 'account_update', 'value' => ['event' => 'DISABLED_UPDATE']]]];
    $forged['entry'][] = CloudApi::inboundText('5550001', 'wamid.MINE')['entry'][0];
    ownDeliver($mine['webhook_url'], $forged, OWN_SECRET)->assertOk();

    expect(ownMessages($this->ws))->toBe(['wamid.MINE'])->and(ownMessages($other['workspace']))->toBe([])->and(ownMessages($trik['workspace']))->toBe([]);
    foreach ([$other['workspace'], $trik['workspace']] as $ws) {
        expect(inWs($ws, fn () => WebhookEvent::query()->count()))->toBe(0)
            ->and(inWs($ws, fn () => WhatsAppNumber::query()->sole()))->account_status->not->toBe('DISABLED')->own_app_verified_at->toBeNull();
    }
    // nor with a right signature at the other seller's address
    ownDeliver($theirs['webhook_url'], $forged, OWN_SECRET)->assertUnauthorized();
});

it('keeps a delivery inside its own app, even between two apps of one workspace', function (): void {
    $first = ownConnect($this->owner['headers']);
    $this->meta->secrets['4440002'] = str_repeat('f', 32);
    $this->meta->debug['app_id'] = '4440002';
    $second = ownConnect($this->owner['headers'], ['app_id' => '4440002', 'app_secret' => str_repeat('f', 32)], ['external_id' => '5550002']);
    expect($second['webhook_url'])->not->toBe($first['webhook_url']);

    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550002', 'wamid.WRONGAPP'), OWN_SECRET)->assertOk();
    expect(ownMessages($this->ws))->toBe([]);
});

it('gives two numbers on one app one address, and both receive there', function (): void {
    $first = ownConnect($this->owner['headers']);
    ownHandshake($first['webhook_url'], $first['verify_token'])->assertOk();
    $second = ownConnect($this->owner['headers'], [], ['external_id' => '5550002']);
    expect($second['webhook_url'])->toBe($first['webhook_url'])->and($second['verify_token'])->toBeNull(); // confirmed: not shown again

    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550002', 'wamid.B'), OWN_SECRET)->assertOk();
    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550001', 'wamid.A'), OWN_SECRET)->assertOk();
    expect(inWs($this->ws, fn () => Message::query()->pluck('number_id', 'provider_message_id')->all()))->toEqual(['wamid.A' => $first['id'], 'wamid.B' => $second['id']]);
});

it('answers the handshake only for the app\'s own verify token', function (): void {
    $mine = ownConnect($this->owner['headers']);
    $path = (string) parse_url($mine['webhook_url'], PHP_URL_PATH);

    foreach (['trik-verify', 'wrong', '', null] as $token) {
        ownHandshake($mine['webhook_url'], $token)->assertForbidden();
    }
    test()->get($path.'?hub.mode=subscribe&hub.verify_token[]=x&hub.challenge=1')->assertForbidden();
    test()->get($path.'?hub.mode=subscribe&hub.verify_token='.$mine['verify_token'].'&hub.challenge='.urlencode('<script>1</script>'))->assertForbidden();
    test()->get($path.'?hub.verify_token='.$mine['verify_token'].'&hub.challenge=1')->assertForbidden();
    // an unknown address looks the same, and this token opens nothing at Trik's shared one
    ownHandshake('/webhooks/whatsapp/meta_app/'.str()->uuid(), $mine['verify_token'])->assertForbidden();
    test()->get('/webhooks/whatsapp/meta_cloud?hub.mode=subscribe&hub.verify_token='.$mine['verify_token'].'&hub.challenge=1')->assertForbidden();

    ownHandshake($mine['webhook_url'], $mine['verify_token'])->assertOk();
});

it('limits bad deliveries per address and caller, and unknown addresses per caller', function (): void {
    $mine = ownConnect($this->owner['headers']);
    for ($i = 0; $i < 60; $i++) {
        ownDeliver($mine['webhook_url'], ['entry' => []], 'nope')->assertUnauthorized();
    }
    ownDeliver($mine['webhook_url'], ['entry' => []], OWN_SECRET)->assertStatus(429)->assertHeader('Retry-After');
    ownDeliver('/webhooks/whatsapp/meta_cloud', ['entry' => []], 'trik-app-secret')->assertOk(); // nobody else is held up

    for ($i = 0; $i < 300; $i++) { // somebody going through addresses
        ownDeliver('/webhooks/whatsapp/meta_app/'.str()->uuid(), ['entry' => []], 'x')->assertUnauthorized();
    }
    ownDeliver('/webhooks/whatsapp/meta_app/'.str()->uuid(), ['entry' => []], 'x')->assertStatus(429);
});

it('says what is wrong, with a stable code, and saves nothing', function (string $code, array $credentials, array $meta, array $extra = []): void {
    foreach ($meta as $key => $value) {
        $this->meta->{$key} = is_array($value) && is_array($this->meta->{$key}) && ! array_is_list($value) ? [...$this->meta->{$key}, ...$value] : $value;
    }
    $res = inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/numbers', ownBody($credentials, $extra))->assertStatus($code === 'own-app-meta-unavailable' ? 503 : 422)->assertJsonPath('code', $code);

    expect($res->content())->not->toContain(OWN_SECRET)->not->toContain(OWN_TOKEN)->not->toContain('Malformed');
    expect(inWs($this->ws, fn () => [WhatsAppNumber::query()->count(), MetaApp::query()->count()]))->toBe([0, 0]);
})->with([
    'another app\'s secret' => ['own-app-secret-wrong', ['app_secret' => str_repeat('0', 32)], []],
    'a token that ended' => ['own-app-token-invalid', [], ['debug' => ['is_valid' => false]]],
    'a token of another app' => ['own-app-token-other-app', [], ['debug' => ['app_id' => '999999']]],
    'a token Meta won\'t show this app' => ['own-app-token-other-app', [], ['debug' => null]],
    'the 24-hour token of the start page' => ['own-app-token-temporary', [], ['debug' => ['expires_at' => time() + 86_000]]],
    'a permission is missing' => ['own-app-token-permissions', [], ['debug' => ['scopes' => ['whatsapp_business_messaging']]]],
    'an account the token can\'t see' => ['own-app-account-not-found', [], [], ['waba_id' => '7779999']],
    'a number of another account' => ['own-app-number-not-in-account', [], [], ['external_id' => '5558888']],
    'not registered yet' => ['own-app-number-not-registered', [], ['platform' => 'NOT_APPLICABLE']],
    'registered with another PIN' => ['own-app-pin-wrong', ['pin' => '123456'], ['platform' => 'NOT_APPLICABLE', 'register' => 133005]],
    'Meta is down' => ['own-app-meta-unavailable', [], ['down' => true]],
]);

it('names the missing permission, and registers a new number with the seller\'s PIN without keeping it', function (): void {
    $this->meta->debug['scopes'] = ['whatsapp_business_messaging'];
    inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/numbers', ownBody())->assertStatus(422)->assertJsonPath('missing', ['whatsapp_business_management']);

    $this->meta->debug['scopes'][] = 'whatsapp_business_management';
    $this->meta->platform = 'NOT_APPLICABLE';
    $number = ownConnect($this->owner['headers'], ['pin' => '482913']);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/5550001/register') && $r['pin'] === '482913');
    expect(inWs($this->ws, fn () => WhatsAppNumber::query()->findOrFail($number['id'])->credentials))->not->toHaveKey('pin');
});

it('falls back to Copy when Meta doesn\'t let Trik set the address, and never takes another tool\'s', function (): void {
    $this->meta->subscriptions = false;
    $number = ownConnect($this->owner['headers']);
    expect($number['own_app'])->toMatchArray(['callback' => 'manual', 'callback_error' => 'app'])->and($number['verify_token'])->not->toBeNull();
    inboxAs($this->owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$number['id']}")->assertOk();

    [$this->meta->subscriptions, $this->meta->override] = [true, false];
    expect(ownConnect($this->owner['headers'])['own_app'])->toMatchArray(['callback' => 'manual', 'callback_error' => 'account']);
    inboxAs($this->owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$number['id']}")->assertOk();

    // the app already sends to the seller's own system: only this account's address is set
    [$this->meta->override, $this->meta->app_callback] = [true, 'https://crm.example.com/meta'];
    $before = Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/subscriptions'))->count();
    expect(ownConnect($this->owner['headers'])['own_app']['callback'])->toBe('automatic');
    expect(Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/subscriptions'))->count())->toBe($before);

    // and without the messages field there, the seller has to turn it on
    $this->meta->app_fields = ['account_update'];
    $id = inWs($this->ws, fn () => WhatsAppNumber::query()->sole()->id);
    inboxAs($this->owner['headers'])->postJson("/v1/whatsapp/numbers/{$id}/own-app/callback")->assertOk()->assertJsonPath('data.own_app.callback_error', 'app');
});

it('keeps the secrets encrypted, out of every answer, the audit log and the queue', function (): void {
    Queue::fake([ReleaseMetaCallback::class]);
    $number = ownConnect($this->owner['headers']);
    $verify = $number['verify_token'];
    $rows = inWs($this->ws, fn (): string => json_encode([DB::table('whatsapp_numbers')->get(), DB::table('whatsapp_meta_apps')->get(), Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->get()], JSON_THROW_ON_ERROR));
    expect($rows)->toContain('own_app'); // the audit row is really among them
    foreach ([OWN_SECRET, OWN_TOKEN, $verify] as $secret) {
        expect($rows)->not->toContain($secret);
        foreach (['', "/{$number['id']}/health"] as $path) {
            expect(inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/numbers'.$path)->assertOk()->content())->not->toContain($secret);
        }
    }
    expect(json_encode(inWs($this->ws, fn () => MetaApp::query()->sole()), JSON_THROW_ON_ERROR))->not->toContain('credentials');

    $answer = inboxAs($this->owner['headers'])->postJson("/v1/whatsapp/numbers/{$number['id']}/own-app/callback")->assertOk();
    expect($answer->headers->get('Cache-Control'))->toContain('no-store')->and($answer->content())->not->toContain(OWN_SECRET);
    ownHandshake($number['webhook_url'], $verify)->assertForbidden(); // the old token stopped
    ownHandshake($number['webhook_url'], $answer->json('data.verify_token'))->assertOk();
});

it('never repeats a token Meta quotes back when a message fails', function (): void {
    $number = ownConnect($this->owner['headers']);
    $this->meta->platform = 'CLOUD_API';
    inWs($this->ws, function () use ($number): void {
        $model = WhatsAppNumber::query()->findOrFail($number['id']);
        $provider = app(ProviderRegistry::class)->for(new ConnectedNumber($model->id, Provider::MetaCloud, '5550001', '7779999', $model->credentials));
        expect(fn () => $provider->templates())->toThrow(ProviderRequestFailed::class);
        $this->meta->wabas = [];
        try {
            $provider->templates();
        } catch (ProviderRequestFailed $e) {
            expect($e->getMessage())->not->toContain(OWN_TOKEN);
        }
        $this->meta->down = true;
        try {
            $provider->numberInfo();
        } catch (ProviderRequestFailed $e) {
            expect($e->getMessage())->not->toContain('appsecret_proof');
        }
    });
});

it('replaces the token or the secret alone, for every number on the app, without a gap', function (): void {
    $first = ownConnect($this->owner['headers']);
    $second = ownConnect($this->owner['headers'], [], ['external_id' => '5550002']);
    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550001', 'wamid.1'), OWN_SECRET)->assertOk();

    // the token of one number
    $data = inboxAs($this->owner['headers'])->putJson("/v1/whatsapp/numbers/{$first['id']}/own-app", ['access_token' => 'EAABsellerSystemUserToken0002'])->assertOk()->json('data');
    expect($data['webhook_url'])->toBe($first['webhook_url'])->and($data['own_app']['state'])->toBe('receiving');

    // the app's secret: the old one stops, the other number's calls carry the new proof
    $new = str_repeat('9', 32);
    $this->meta->secrets['4440001'] = $new;
    inboxAs($this->owner['headers'])->putJson("/v1/whatsapp/numbers/{$first['id']}/own-app", ['app_secret' => $new])->assertOk();
    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550001', 'wamid.2'), OWN_SECRET)->assertUnauthorized();
    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550001', 'wamid.2'), $new)->assertOk();
    expect(ownMessages($this->ws))->toBe(['wamid.1', 'wamid.2']);
    expect(inWs($this->ws, fn () => WhatsAppNumber::query()->pluck('credentials', 'id')->all()))
        ->{$first['id']}->toMatchArray(['access_token' => 'EAABsellerSystemUserToken0002', 'appsecret_proof' => hash_hmac('sha256', 'EAABsellerSystemUserToken0002', $new)])
        ->{$second['id']}->toMatchArray(['access_token' => OWN_TOKEN, 'appsecret_proof' => hash_hmac('sha256', OWN_TOKEN, $new)]);

    // another app needs its own secret, and a wrong value changes nothing
    inboxAs($this->owner['headers'])->putJson("/v1/whatsapp/numbers/{$first['id']}/own-app", ['app_id' => '4440002'])->assertStatus(422)->assertJsonPath('errors.app_secret.0', 'This is needed.');
    inboxAs($this->owner['headers'])->putJson("/v1/whatsapp/numbers/{$first['id']}/own-app", ['app_secret' => OWN_SECRET])->assertStatus(422)->assertJsonPath('code', 'own-app-secret-wrong');
    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550001', 'wamid.3'), $new)->assertOk();
});

it('disconnects: the address dies, the secrets go with the last number, and Meta is asked to stop', function (): void {
    Queue::fake([ReleaseMetaCallback::class]);
    $first = ownConnect($this->owner['headers']);
    $second = ownConnect($this->owner['headers'], [], ['external_id' => '5550002']);

    inboxAs($this->owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$first['id']}")->assertOk();
    Queue::assertNothingPushed(); // the other number is on the same account
    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550001', 'wamid.GONE'), OWN_SECRET)->assertOk();
    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550002', 'wamid.STAYS'), OWN_SECRET)->assertOk();
    expect(ownMessages($this->ws))->toBe(['wamid.STAYS']);

    inboxAs($this->owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$second['id']}")->assertOk();
    Queue::assertPushed(ReleaseMetaCallback::class, 1);
    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550002', 'wamid.LATE'), OWN_SECRET)->assertUnauthorized();
    expect(inWs($this->ws, fn () => [MetaApp::query()->count(), WhatsAppNumber::query()->whereNotNull('meta_app_id')->count()]))->toBe([0, 0]);

    // connected again: a new address, the same number and history
    expect(ownConnect($this->owner['headers'], [], ['external_id' => '5550002']))->id->toBe($second['id'])->webhook_url->not->toBe($second['webhook_url']);
});

it('takes its address off the account at Meta only while it is still there', function (): void {
    $run = fn (string $url) => app()->call([new ReleaseMetaCallback('7770001', OWN_TOKEN, OWN_SECRET, $url), 'handle']);
    $posts = fn (): int => Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/subscribed_apps'))->count();
    $this->meta->overrides = ['https://crm.example.com/meta'];
    $run('https://api.trik.test/webhooks/whatsapp/meta_app/1');
    expect($posts())->toBe(0);
    $this->meta->overrides = ['https://api.trik.test/webhooks/whatsapp/meta_app/1'];
    $run('https://api.trik.test/webhooks/whatsapp/meta_app/1');
    expect($posts())->toBe(1);
});

it('moves a number from Trik\'s app to the seller\'s without losing a message, and back', function (): void {
    Queue::fake([ReleaseMetaCallback::class]);
    $id = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::MetaCloud, '5550001', ['access_token' => 'trik-token'], '7770001'))->id;
    $shared = '/webhooks/whatsapp/meta_cloud';
    ownDeliver($shared, CloudApi::inboundText('5550001', 'wamid.1'), 'trik-app-secret')->assertOk();

    $moved = inboxAs($this->owner['headers'])->putJson("/v1/whatsapp/numbers/{$id}/own-app", ['app_id' => '4440001', 'app_secret' => OWN_SECRET, 'access_token' => OWN_TOKEN])->assertOk()->json('data');
    expect($moved['id'])->toBe($id)->and($moved['own_app']['state'])->toBe('waiting')->and($moved['webhook_verified_at'])->toBeNull();
    ownDeliver($shared, CloudApi::inboundText('5550001', 'wamid.2'), 'trik-app-secret')->assertOk(); // until the new app delivers
    ownDeliver($moved['webhook_url'], CloudApi::inboundText('5550001', 'wamid.3'), OWN_SECRET)->assertOk();
    ownDeliver($shared, CloudApi::inboundText('5550001', 'wamid.4'), 'trik-app-secret')->assertOk(); // now only the seller's app counts
    ownDeliver($shared, ['entry' => [['id' => '7770001', 'changes' => [['field' => 'account_update', 'value' => ['event' => 'DISABLED_UPDATE']]]]]], 'trik-app-secret')->assertOk();
    expect(ownMessages($this->ws))->toBe(['wamid.1', 'wamid.2', 'wamid.3'])
        ->and(inWs($this->ws, fn () => WhatsAppNumber::query()->findOrFail($id)->account_status))->not->toBe('DISABLED');

    // Trik's own signup connects the same number again
    inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::MetaCloud, '5550001', ['access_token' => 'trik-token'], '7770001'));
    ownDeliver($moved['webhook_url'], CloudApi::inboundText('5550001', 'wamid.5'), OWN_SECRET)->assertUnauthorized();
    ownDeliver($shared, CloudApi::inboundText('5550001', 'wamid.6'), 'trik-app-secret')->assertOk();
    expect(ownMessages($this->ws))->toBe(['wamid.1', 'wamid.2', 'wamid.3', 'wamid.6'])->and(inWs($this->ws, fn () => MetaApp::query()->count()))->toBe(0);
    Queue::assertPushed(ReleaseMetaCallback::class, 1);
});

it('moves a number between 360dialog and the seller\'s app as the same number, only for the same phone', function (): void {
    Queue::fake([ReleaseMetaCallback::class]);
    $id = inWs($this->ws, fn () => WhatsAppNumber::query()->create(['provider' => '360dialog', 'external_id' => 'ch-1', 'display_phone_number' => '+20 100 000 0001', 'credentials' => ['api_key' => 'k', 'webhook_secret' => 's'], 'status' => 'active', 'label' => 'Shop']))->id;
    $put = fn (string $phoneId) => inboxAs($this->owner['headers'])->putJson("/v1/whatsapp/numbers/{$id}/own-app", ['app_id' => '4440001', 'app_secret' => OWN_SECRET, 'access_token' => OWN_TOKEN, 'waba_id' => '7770001', 'external_id' => $phoneId]);

    $put('5550002')->assertStatus(422)->assertJsonPath('code', 'own-app-number-other-phone');
    $moved = $put('5550001')->assertOk()->json('data');
    expect($moved)->toMatchArray(['id' => $id, 'provider' => 'meta_cloud', 'external_id' => '5550001', 'label' => 'Shop']);
    ownDeliver($moved['webhook_url'], CloudApi::inboundText('5550001', 'wamid.1'), OWN_SECRET)->assertOk();

    // back through 360dialog's onboarding: the same phone stays the same number
    config(['whatsapp.providers.360dialog.partner_id' => 'P', 'whatsapp.providers.360dialog.partner_api_key' => 'pk']);
    Http::fake([
        'hub.360dialog.io/api/v2/partners/P/channels/ch-2/api_keys' => Http::response(['api_key' => 'k2'], 201),
        'hub.360dialog.io/api/v2/partners/P/channels*' => Http::response(['partner_channels' => [['id' => 'ch-2', 'client' => ['id' => 'c'], 'status' => 'running', 'waba_account' => ['id' => '123456'], 'setup_info' => ['phone_number' => '201000000001']]]]),
        'waba-v2.360dialog.io/*' => Http::response([]),
    ]);
    $start = inboxAs($this->owner['headers'])->withHeader('Idempotency-Key', (string) str()->uuid())->postJson('/v1/whatsapp/onboarding', ['provider' => '360dialog'])->assertCreated()->json('data');
    inboxAs($this->owner['headers'])->withHeader('Idempotency-Key', (string) str()->uuid())->postJson("/v1/whatsapp/onboarding/{$start['id']}/complete", ['state' => $start['state'], 'client_id' => 'c', 'channel_id' => 'ch-2'])
        ->assertCreated()->assertJsonPath('data.number.id', $id)->assertJsonPath('data.number.provider', '360dialog');
    ownDeliver($moved['webhook_url'], CloudApi::inboundText('5550001', 'wamid.2'), OWN_SECRET)->assertUnauthorized();
    expect(inWs($this->ws, fn () => WhatsAppNumber::query()->count()))->toBe(1)->and(ownMessages($this->ws))->toBe(['wamid.1']);
});

it('is for people who manage numbers, in their own workspace, where the feature is on', function (): void {
    $number = ownConnect($this->owner['headers']);
    $put = "/v1/whatsapp/numbers/{$number['id']}/own-app";
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $other = ownerWithWorkspace('Other');

    foreach ([[$agent, 403], [$other, 404]] as [$who, $status]) {
        inboxAs($who['headers'])->putJson($put, ['app_secret' => OWN_SECRET])->assertStatus($status);
        inboxAs($who['headers'])->postJson("{$put}/callback")->assertStatus($status);
    }
    inboxAs($other['headers'])->postJson('/v1/whatsapp/numbers', ownBody())->assertConflict()->assertJsonPath('code', 'number-connected-elsewhere');
    inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/numbers', ownBody())->assertConflict()->assertJsonPath('code', 'number-already-connected');
    inboxAs($this->owner['headers'])->putJson($put, ['app_id' => '444/../me', 'access_token' => "x\r\nHost: y", 'pin' => '12'])->assertStatus(422)->assertJsonValidationErrors(['app_id', 'access_token', 'pin']);

    config(['trik.features.own_meta_app' => 'none']);
    inboxAs($this->owner['headers'])->putJson($put, ['app_secret' => OWN_SECRET])->assertNotFound();
    inboxAs($other['headers'])->postJson('/v1/whatsapp/numbers', ownBody())->assertNotFound();
    // a number already set up keeps receiving
    ownDeliver($number['webhook_url'], CloudApi::inboundText('5550001', 'wamid.OFF'), OWN_SECRET)->assertOk();
    expect(ownMessages($this->ws))->toBe(['wamid.OFF']);
});

it('stops guessing: a workspace asks Meta a limited number of times an hour', function (): void {
    RateLimiter::increment('own-app-checks:'.$this->ws, 3600, OwnMetaApp::CHECKS_PER_HOUR);
    inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/numbers', ownBody())->assertStatus(429)->assertJsonPath('code', 'rate-limited');
    Http::assertNothingSent();
});

it('fails closed when the app\'s secrets can\'t be read, and the form is the way out', function (): void {
    $number = ownConnect($this->owner['headers']);
    inWs($this->ws, fn () => DB::table('whatsapp_meta_apps')->update(['credentials' => 'garbage']));
    ownDeliver($number['webhook_url'], CloudApi::inboundText('5550001', 'wamid.1'), OWN_SECRET)->assertUnauthorized();
    ownHandshake($number['webhook_url'], $number['verify_token'])->assertForbidden();

    inboxAs($this->owner['headers'])->putJson("/v1/whatsapp/numbers/{$number['id']}/own-app", ['app_secret' => OWN_SECRET, 'access_token' => OWN_TOKEN])->assertOk();
    ownDeliver($number['webhook_url'], CloudApi::inboundText('5550001', 'wamid.1'), OWN_SECRET)->assertOk();
});

it('goes with its workspace, and the daily cleanup drops an app nobody uses', function (): void {
    ownConnect($this->owner['headers']);
    inWs($this->ws, fn () => DB::table('whatsapp_meta_apps')->update(['updated_at' => now()->subDays(2)]));
    $clean = fn () => inWs($this->ws, fn () => DB::delete(MaintainCommand::DROP_UNUSED_APPS)); // the command's owner connection can't see this test's rows
    $clean();
    expect(inWs($this->ws, fn () => MetaApp::query()->count()))->toBe(1); // in use

    // what a rollback can leave behind: v1.8.0 disconnects a number without knowing about its app
    inWs($this->ws, fn () => DB::table('whatsapp_numbers')->update(['status' => 'disconnected']));
    $clean();
    expect(inWs($this->ws, fn () => MetaApp::query()->count()))->toBe(0);

    $rule = DB::selectOne("select confdeltype from pg_constraint where conrelid = 'whatsapp_meta_apps'::regclass and confrelid = 'workspaces'::regclass");
    expect($rule->confdeltype)->toBe('c');
});

/** A delivery from an address of its own: Meta's servers, or a stranger. */
function ownDeliverFrom(string $ip, string $url, array $payload, string $secret): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    app('auth')->forgetGuards();

    return test()->flushHeaders()->call('POST', (string) parse_url($url, PHP_URL_PATH), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret), 'REMOTE_ADDR' => $ip,
    ], $body);
}

it('lets a stranger\'s bad calls at an address hold up the stranger only, never Meta', function (): void {
    $mine = ownConnect($this->owner['headers']);
    for ($i = 0; $i < 60; $i++) {
        ownDeliverFrom('203.0.113.7', $mine['webhook_url'], ['entry' => []], 'nope')->assertUnauthorized();
    }
    ownDeliverFrom('203.0.113.7', $mine['webhook_url'], ['entry' => []], 'nope')->assertStatus(429);
    ownDeliverFrom('198.51.100.9', $mine['webhook_url'], CloudApi::inboundText('5550001', 'wamid.META'), OWN_SECRET)->assertOk();
    expect(ownMessages($this->ws))->toBe(['wamid.META']);
});

it('lets a disconnected seller\'s app, which Meta keeps calling for days, hold up nobody else', function (): void {
    Queue::fake([ReleaseMetaCallback::class]);
    $gone = ownConnect($this->owner['headers']);
    inboxAs($this->owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$gone['id']}")->assertOk();
    $live = ownConnect($this->owner['headers'], [], ['external_id' => '5550002']);

    // all of it comes from the same few addresses of Meta's
    for ($i = 0; $i < 320; $i++) {
        ownDeliverFrom('198.51.100.9', $gone['webhook_url'], ['entry' => []], OWN_SECRET);
    }
    ownDeliverFrom('198.51.100.9', $gone['webhook_url'], ['entry' => []], OWN_SECRET)->assertStatus(429);
    ownDeliverFrom('198.51.100.9', '/webhooks/whatsapp/meta_cloud', ['entry' => []], 'trik-app-secret')->assertOk();
    ownDeliverFrom('198.51.100.9', $live['webhook_url'], CloudApi::inboundText('5550002', 'wamid.LIVE'), OWN_SECRET)->assertOk();
    expect(ownMessages($this->ws))->toBe(['wamid.LIVE']);
});

it('answers a stranger the same whether the address exists or not', function (): void {
    $mine = ownConnect($this->owner['headers']);
    $answers = [];
    foreach ([$mine['webhook_url'], '/webhooks/whatsapp/meta_app/'.str()->uuid()] as $url) {
        $post = ownDeliver($url, ['entry' => []], 'nope');
        $get = ownHandshake($url, 'nope');
        $answers[] = [$post->status(), $post->json('code'), $post->json('detail'), $get->status(), $get->content()];
    }
    expect($answers[0])->toBe($answers[1])->and($answers[0][0])->toBe(401);
});

it('never takes an account\'s messages away from another workspace on the same app', function (): void {
    $first = ownConnect($this->owner['headers']);
    ownDeliver($first['webhook_url'], CloudApi::inboundText('5550001', 'wamid.1'), OWN_SECRET)->assertOk();
    $posts = fn (string $end): int => Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), $end))->count();
    $other = ownerWithWorkspace('Second brand');

    // the same account: Meta keeps one address per app and account, so the first workspace would go silent
    $overrides = $posts('/subscribed_apps');
    inboxAs($other['headers'])->postJson('/v1/whatsapp/numbers', ownBody([], ['external_id' => '5550002']))->assertConflict()->assertJsonPath('code', 'own-app-account-elsewhere');
    expect($posts('/subscribed_apps'))->toBe($overrides)
        ->and(inWs($other['workspace'], fn () => [WhatsAppNumber::query()->count(), MetaApp::query()->count()]))->toBe([0, 0]);

    // somebody without the app's secret learns nothing from it
    inboxAs($other['headers'])->postJson('/v1/whatsapp/numbers', ownBody(['app_secret' => str_repeat('0', 32)], ['external_id' => '5550002']))->assertStatus(422)->assertJsonPath('code', 'own-app-secret-wrong');

    // another account of the same app is fine, and the app's own address stays the first workspace's
    $this->meta->wabas['7770002'] = [['id' => '5550003', 'display_phone_number' => '+20 100 000 0003']];
    $this->meta->app_callback = $first['webhook_url'];
    $subscriptions = $posts('/subscriptions');
    $second = ownConnect($other['headers'], [], ['external_id' => '5550003', 'waba_id' => '7770002']);
    expect($posts('/subscriptions'))->toBe($subscriptions)->and($second['own_app']['callback'])->toBe('automatic');

    // once the first is gone, its account and its address are free
    Queue::fake([ReleaseMetaCallback::class]);
    inboxAs($this->owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$first['id']}")->assertOk();
    ownConnect($other['headers'], [], ['external_id' => '5550002']);
    expect($posts('/subscriptions'))->toBe($subscriptions + 1);
});

it('says a number is still kept by another workspace instead of "try again in a moment" for ever', function (): void {
    Queue::fake([ReleaseMetaCallback::class]);
    $first = ownConnect($this->owner['headers']);
    inboxAs($this->owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$first['id']}")->assertOk();
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->postJson('/v1/whatsapp/numbers', ownBody())->assertConflict()->assertJsonPath('code', 'number-connected-elsewhere');
    expect(inWs($other['workspace'], fn () => MetaApp::query()->count()))->toBe(0);
});
