<?php

declare(strict_types=1);

use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Identity\Domain\Totp;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\QueuedVerifyEmail;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/*
 * APP_KEY rotation (#362, docs/runbooks/app-key-rotation.md): with APP_KEY=B and APP_PREVIOUS_KEYS=A, everything
 * written under A keeps working until `trik:keys:reencrypt` has run; once A is removed, what was missed fails closed
 * for that one record, with a clear error and no retry loop.
 */

const KR_PASSWORD = 'Secret-pass-123';

beforeEach(function (): void {
    $this->a = (string) config('app.key');
    $this->b = newAppKey();
});

/** A user with two-step sign-in on (set up through the API, under the current key). Returns [user, secret]. */
function krTwoFactorUser(): array
{
    $user = User::factory()->create(['password' => KR_PASSWORD]);
    $headers = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken];
    $secret = (string) inboxAs($headers)->postJson('/v1/auth/two-factor/setup', ['password' => KR_PASSWORD])->assertOk()->json('data.secret');
    inboxAs($headers)->postJson('/v1/auth/two-factor/confirm', ['code' => Totp::code($secret, Totp::step(now()->getTimestamp()))])->assertOk();
    test()->travel(Totp::PERIOD)->seconds(); // past the step used to confirm

    return [$user, $secret];
}

function krChallenge(User $user): string
{
    app('auth')->forgetGuards();

    return (string) test()->flushHeaders()->postJson('/v1/auth/login', ['email' => $user->email, 'password' => KR_PASSWORD, 'device_name' => 't'])
        ->assertOk()->assertJsonPath('two_factor', true)->json('challenge');
}

/** A Fake number connected in a new workspace, under the current key. */
function krNumber(): array
{
    $owner = ownerWithWorkspace();
    $number = inWs($owner['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PN-'.Str::random(8), ['api_key' => 'k']));

    return [$owner, $number, (string) $number->webhookSecret()];
}

it('reads every encrypted column written under the previous key', function (): void {
    [$owner, $number] = krNumber();
    $store = inWs($owner['workspace'], fn (): Store => Store::query()->create(['platform' => 'shopify', 'shop_domain' => 'kr.myshopify.com', 'access_token' => 'shpat_A', 'webhook_secret' => 'eo-secret']));

    useAppKeys($this->b, [$this->a]);

    inWs($owner['workspace'], function () use ($number, $store): void {
        expect(WhatsAppNumber::query()->findOrFail($number->id)->credentials['api_key'])->toBe('k')
            ->and(Store::query()->findOrFail($store->id)->access_token)->toBe('shpat_A')
            ->and(Store::query()->findOrFail($store->id)->webhook_secret)->toBe('eo-secret');
    });
    inboxAs($owner['headers'])->getJson('/v1/whatsapp/numbers')->assertOk()->assertJsonPath('data.0.id', $number->id)
        ->assertJsonPath('data.0.capabilities', fn (array $c): bool => $c !== []);

    // and a write after the switch uses B
    inWs($owner['workspace'], fn () => Store::query()->findOrFail($store->id)->update(['access_token' => 'shpat_B']));
    $raw = (string) inWs($owner['workspace'], fn () => DB::table('commerce_stores')->where('id', $store->id)->value('access_token'));
    useAppKeys($this->b);
    expect(Crypt::decryptString($raw))->toBe('shpat_B');
});

it('signs in with two steps set up under the previous key', function (): void {
    [$user, $secret] = krTwoFactorUser();

    useAppKeys($this->b, [$this->a]);

    test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => krChallenge($user), 'code' => Totp::code($secret, Totp::step(now()->getTimestamp())), 'device_name' => 't'])
        ->assertOk()->assertJsonPath('user.id', $user->id);
});

it('opens a verify-email link signed with the previous key, and refuses it once that key is gone', function (): void {
    Notification::fake();
    $user = User::factory()->unverified()->create();
    $user->sendEmailVerificationNotification();
    $url = '';
    Notification::assertSentTo($user, QueuedVerifyEmail::class, function (QueuedVerifyEmail $n) use ($user, &$url): bool {
        $url = (string) $n->toMail($user)->actionUrl;

        return true;
    });

    useAppKeys($this->b);
    $this->get($url)->assertForbidden(); // B alone doesn't know the signature

    useAppKeys($this->b, [$this->a]);
    $this->get($url)->assertRedirect('http://localhost:3000/verified');
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('reads a cookie encrypted with the previous key', function (): void {
    $name = (string) config('session.cookie');
    $cookie = Crypt::encrypt(CookieValuePrefix::create($name, Crypt::getKey()).'session-id-123', false);

    useAppKeys($this->b, [$this->a]);

    $seen = null;
    app(EncryptCookies::class)->handle(Request::create('/', 'GET', [], [$name => $cookie]), function (Request $r) use ($name, &$seen) {
        $seen = $r->cookies->get($name);

        return response('ok');
    });
    expect($seen)->toBe('session-id-123');

    useAppKeys($this->b); // once A is gone: the cookie is dropped (signed out), nothing breaks
    app(EncryptCookies::class)->handle(Request::create('/', 'GET', [], [$name => $cookie]), function (Request $r) use ($name, &$seen) {
        $seen = $r->cookies->get($name);

        return response('ok');
    });
    expect($seen)->toBeNull();
});

it('keeps the System Lab Shopify secret through a rotation', function (): void {
    // pinned (production): the rotation doesn't change it
    config(['commerce.shopify.lab_secret' => 'pinned-lab-secret']);
    $before = ShopifyInstall::labSecret();
    useAppKeys($this->b, [$this->a]);
    expect(ShopifyInstall::labSecret())->toBe($before)->toBe('pinned-lab-secret')
        ->and(ShopifyInstall::labSecrets())->toBe(['pinned-lab-secret']);

    // derived (no SHOPIFY_LAB_SECRET): what was signed under A is still accepted while A is a previous key
    config(['commerce.shopify.lab_secret' => '']);
    useAppKeys($this->a);
    $underA = ShopifyInstall::labSecret();
    useAppKeys($this->b, [$this->a]);
    expect(ShopifyInstall::labSecret())->not->toBe($underA)
        ->and(ShopifyInstall::labSecrets())->toContain($underA);
});

describe('once the previous key is removed', function (): void {
    it('refuses webhooks for a number whose secret no key reads (401, not a 500 the provider retries)', function (): void {
        [$owner, $number, $secret] = krNumber();
        useAppKeys($this->b);

        test()->flushHeaders()->withHeader('X-Trik-Webhook-Secret', $secret)
            ->postJson("/webhooks/whatsapp/fake/{$number->id}", customerWrites())
            ->assertStatus(401)->assertJsonPath('code', 'invalid-signature');

        // the numbers list still loads, and connecting it again repairs it
        inboxAs($owner['headers'])->getJson('/v1/whatsapp/numbers')->assertOk()->assertJsonPath('data.0.capabilities', []);
        $again = inWs($owner['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, $number->external_id, ['api_key' => 'k2']));
        expect($again->id)->toBe($number->id);
        test()->flushHeaders()->withHeader('X-Trik-Webhook-Secret', (string) $again->webhookSecret())
            ->postJson("/webhooks/whatsapp/fake/{$number->id}", customerWrites())->assertOk();
    });

    it('refuses EasyOrders webhooks for a store whose secret no key reads', function (): void {
        config(['trik.features.commerce' => 'all']);
        $owner = ownerWithWorkspace();
        $hook = Str::random(48);
        inWs($owner['workspace'], fn () => Store::query()->create([
            'platform' => 'easyorders', 'shop_domain' => 'eo-kr', 'access_token' => 'k', 'webhook_secret' => 'eo-secret',
            'webhook_token_hash' => hash('sha256', $hook),
        ]));
        useAppKeys($this->b);

        test()->flushHeaders()->withHeader('secret', 'eo-secret')->postJson("/webhooks/easyorders/{$hook}", ['id' => 'x'])
            ->assertStatus(401)->assertJsonPath('code', 'invalid-signature');
    });

    it('fails a send once, without retries, and says why on the message', function (): void {
        [$owner, $number] = krNumber();
        useAppKeys($this->b);
        config(['queue.default' => 'database']);

        $id = (string) inboxAs($owner['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/v1/whatsapp/numbers/{$number->id}/messages", ['to' => '01012345678', 'type' => 'text', 'text' => 'hi'])
            ->assertAccepted()->json('data.id');
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

        $row = inWs($owner['workspace'], fn () => DB::table('whatsapp_messages')->where('id', $id)->first(['status', 'error']));
        expect($row->status)->toBe('failed')
            ->and(json_decode((string) $row->error, true)['code'] ?? null)->toBe('credentials-unreadable')
            ->and(DB::table('jobs')->count())->toBe(0) // not released for another try
            ->and(DB::table('failed_jobs')->where('exception', 'like', '%UnreadableSecret%')->count())->toBe(1)
            ->and((string) DB::table('failed_jobs')->value('exception'))->not->toContain('api_key');
    });

    it('answers 409 secret-unreadable to a two-step sign-in it can no longer check', function (): void {
        [$user, $secret] = krTwoFactorUser();
        useAppKeys($this->b);

        test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => krChallenge($user), 'code' => Totp::code($secret, Totp::step(now()->getTimestamp())), 'device_name' => 't'])
            ->assertStatus(409)->assertJsonPath('code', 'secret-unreadable');
    });
});
