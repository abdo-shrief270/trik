<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Application\SignInDevices;
use Modules\Identity\Application\TwoFactor;
use Modules\Identity\Domain\Totp;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;

/** "New sign-in to your account" (E12), and the notice when two-step sign-in is turned on or off. */
const CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
const SAFARI_PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Mobile/15E148 Safari/604.1';

beforeEach(function (): void {
    config(['trik.sign_in_notices' => true]);
    Notification::fake();
    $this->user = User::factory()->create(['email' => 'mona@example.com']);
});

/** Signs in on the web; `$device` is the browser's own cookie, when it kept one. Returns the response. */
function webSignIn(string $agent = CHROME_WINDOWS, ?string $device = null, string $ip = '196.1.2.3', string $email = 'mona@example.com'): TestResponse
{
    app('auth')->forgetGuards();
    $test = test()->flushHeaders()->flushSession();
    (fn () => $this->defaultCookies = [])->call($test);
    if ($device !== null) {
        $test->withCredentials()->withCookie(SignInDevices::COOKIE, $device);
    }

    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders(['Origin' => 'http://localhost:3000', 'User-Agent' => $agent])
        ->postJson('/v1/auth/login', ['email' => $email, 'password' => 'password'])->assertOk();
}

function deviceOf(TestResponse $response): string
{
    return (string) $response->getCookie(SignInDevices::COOKIE)?->getValue();
}

function newSignIns(User $user): int
{
    return Notification::sent($user, AccountNotice::class, fn (AccountNotice $n): bool => $n->kind === 'new_sign_in')->count();
}

it('tells the owner once about a device the account never signed in from', function (): void {
    $first = webSignIn();
    expect(newSignIns($this->user))->toBe(0); // the first sign-in Trik sees
    expect($first->getCookie(SignInDevices::COOKIE)?->isHttpOnly())->toBeTrue();
    webSignIn(device: deviceOf($first), ip: '10.9.8.7'); // the same browser on another network
    expect(newSignIns($this->user))->toBe(0);

    $phone = webSignIn(SAFARI_PHONE);
    Notification::assertSentTo($this->user, AccountNotice::class, fn (AccountNotice $n): bool => $n->kind === 'new_sign_in' && $n->browser === 'Safari' && $n->os === 'iOS' && ! $n->twoFactor);
    webSignIn(SAFARI_PHONE, deviceOf($phone));
    webSignIn(SAFARI_PHONE); // cookies cleared, the same browser on the same network
    webSignIn();
    expect(newSignIns($this->user))->toBe(1);

    webSignIn(ip: '41.5.6.7'); // the same kind of browser somewhere else, without the cookie
    expect(newSignIns($this->user))->toBe(2);
});

it('forgets a device after 90 days without it', function (): void {
    $device = deviceOf(webSignIn());
    $this->travel(89)->days();
    webSignIn(device: $device);
    $this->travel(89)->days();
    webSignIn(device: $device);
    expect(newSignIns($this->user))->toBe(0);
    $this->travel(91)->days();
    webSignIn(device: $device);
    expect(newSignIns($this->user))->toBe(1)
        ->and(Catalog::table('identity_sign_in_devices')->where('user_id', $this->user->id)->count())->toBe(1);
});

it('stays quiet when signing up and at the first sign-in after it', function (): void {
    $this->withHeaders(['User-Agent' => 'TrikApp'])->postJson('/v1/auth/register', ['name' => 'Omar', 'email' => 'omar@example.com', 'password' => 'Secret-pass-123',
        'password_confirmation' => 'Secret-pass-123', 'workspace_name' => 'Omar Store', 'device_name' => 'Pixel'])->assertCreated();
    $omar = User::query()->where('email', 'omar@example.com')->firstOrFail();
    expect(Catalog::table('identity_sign_in_devices')->where('user_id', $omar->id)->pluck('signed_in')->all())->toBe([false]);
    $signIn = fn (string $device) => $this->postJson('/v1/auth/login', ['email' => 'omar@example.com', 'password' => 'Secret-pass-123', 'device_name' => $device])->assertOk();

    $signIn('Laptop');
    $signIn('Pixel');
    expect(newSignIns($omar))->toBe(0);
    $signIn('Tablet');
    $signIn('Tablet');
    expect(newSignIns($omar))->toBe(1);
});

it('keeps only hashes, never more than 50 devices, and nothing after the account is gone', function (): void {
    foreach (range(1, 30) as $i) {
        webSignIn(ip: "41.5.{$i}.7");
    }
    $rows = Catalog::table('identity_sign_in_devices')->where('user_id', $this->user->id)->get();
    expect($rows)->toHaveCount(50)->and(json_encode($rows))->not->toContain('41.5')->not->toContain('Chrome')
        ->and($rows->pluck('device_hash')->every(fn ($h): bool => preg_match('/^[0-9a-f]{64}$/', (string) $h) === 1))->toBeTrue();

    Catalog::table('users')->where('id', $this->user->id)->delete();
    expect(Catalog::table('identity_sign_in_devices')->where('user_id', $this->user->id)->count())->toBe(0);
});

it('remembers the devices while the email is off, and still knows them after the app key changed', function (): void {
    config(['trik.sign_in_notices' => false]);
    webSignIn();
    $phone = deviceOf(webSignIn(SAFARI_PHONE));
    config(['trik.sign_in_notices' => true]);
    webSignIn(SAFARI_PHONE, $phone);
    expect(newSignIns($this->user))->toBe(0);

    $old = (string) config('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);
    webSignIn();
    expect(newSignIns($this->user))->toBe(0);
});

it('never takes another account\'s device for a known one', function (): void {
    $mona = deviceOf(webSignIn());
    $sara = User::factory()->create(['email' => 'sara@example.com']);
    webSignIn(SAFARI_PHONE, email: 'sara@example.com');
    webSignIn(device: $mona, email: 'sara@example.com');
    expect(newSignIns($sara))->toBe(1);
});

it('tells the owner when two-step sign-in is turned on and off, and says a code was asked for', function (): void {
    $this->user->refresh();
    $setup = app(TwoFactor::class)->setup($this->user, 'password');
    app(TwoFactor::class)->confirm($this->user, Totp::code($setup['secret'], Totp::step(now()->getTimestamp())));
    Notification::assertSentTo($this->user, AccountNotice::class, fn (AccountNotice $n): bool => $n->kind === 'two_factor_on');

    $user = $this->user->refresh();
    config(['trik.sign_in_notices' => true]);
    $step = function (string $device) use ($user, $setup): void {
        $this->travel(1)->minutes();
        app('auth')->forgetGuards();
        $challenge = $this->postJson('/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'device_name' => $device])->assertOk()->json('challenge');
        $this->postJson('/v1/auth/two-factor/challenge', ['challenge' => $challenge, 'code' => Totp::code($setup['secret'], Totp::step(now()->getTimestamp())), 'device_name' => $device])->assertOk();
    };
    $step('Pixel');
    $step('Laptop');
    expect(Notification::sent($user, AccountNotice::class, fn (AccountNotice $n): bool => $n->kind === 'new_sign_in' && $n->twoFactor)->count())->toBe(1);

    $this->travel(1)->minutes();
    app(TwoFactor::class)->disable($user->refresh(), 'password', Totp::code($setup['secret'], Totp::step(now()->getTimestamp())));
    Notification::assertSentTo($user, AccountNotice::class, fn (AccountNotice $n): bool => $n->kind === 'two_factor_off');
});

it('never floods the owner: at most five of these emails in 24 hours', function (): void {
    webSignIn();
    foreach (range(1, 8) as $i) {
        webSignIn('Mozilla/5.0 Changing/'.$i);
    }
    expect(newSignIns($this->user))->toBe(5);
    $this->travel(25)->hours();
    webSignIn('Mozilla/5.0 Changing/9');
    expect(newSignIns($this->user))->toBe(6);
});
