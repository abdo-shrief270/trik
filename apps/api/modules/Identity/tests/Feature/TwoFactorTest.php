<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Modules\Identity\Application\TwoFactor;
use Modules\Identity\Domain\Totp;
use Modules\Identity\Infrastructure\Models\User;

const TF_PASSWORD = 'Secret-pass-123';

function tfUser(): array
{
    $user = User::factory()->create(['password' => TF_PASSWORD]);

    return ['user' => $user, 'headers' => ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken]];
}

/** Sets up and confirms 2FA through the API. Returns [secret, recovery codes]. */
function tfEnable(array $u): array
{
    $secret = (string) inboxAs($u['headers'])->postJson('/v1/auth/two-factor/setup', ['password' => TF_PASSWORD])->assertOk()->json('data.secret');
    $codes = inboxAs($u['headers'])->postJson('/v1/auth/two-factor/confirm', ['code' => Totp::code($secret, Totp::step(now()->getTimestamp()))])->assertOk()->json('data.recovery_codes');

    return [$secret, $codes];
}

function tfLogin(User $user): string
{
    app('auth')->forgetGuards();

    return (string) test()->flushHeaders()->postJson('/v1/auth/login', ['email' => $user->email, 'password' => TF_PASSWORD, 'device_name' => 't'])
        ->assertOk()->assertJsonPath('two_factor', true)->assertJsonMissingPath('token')->assertJsonMissingPath('user')
        ->json('challenge');
}

it('sets up with the password, turns on only with a code, and keeps the secret encrypted', function (): void {
    $u = tfUser();

    inboxAs($u['headers'])->postJson('/v1/auth/two-factor/setup', ['password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('password');

    $res = inboxAs($u['headers'])->postJson('/v1/auth/two-factor/setup', ['password' => TF_PASSWORD])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $secret = (string) $res->json('data.secret');
    expect($res->json('data.otpauth_url'))->toStartWith('otpauth://totp/Trik:')->toContain("secret={$secret}");

    // not on yet: signing in still works with the password alone
    app('auth')->forgetGuards();
    test()->flushHeaders()->postJson('/v1/auth/login', ['email' => $u['user']->email, 'password' => TF_PASSWORD, 'device_name' => 't'])->assertOk()->assertJsonPath('user.two_factor', false);

    inboxAs($u['headers'])->postJson('/v1/auth/two-factor/confirm', ['code' => '000000'])->assertUnprocessable()->assertJsonValidationErrors('code');
    $codes = inboxAs($u['headers'])->postJson('/v1/auth/two-factor/confirm', ['code' => Totp::code($secret, Totp::step(now()->getTimestamp()))])->assertOk()->json('data.recovery_codes');

    expect($codes)->toHaveCount(TwoFactor::RECOVERY_CODES)->each->toMatch('/^[a-z2-9]{5}-[a-z2-9]{5}$/');
    inboxAs($u['headers'])->getJson('/v1/auth/me')->assertOk()->assertJsonPath('user.two_factor', true)->assertJsonMissingPath('user.two_factor_secret');

    $raw = Catalog::table('users')->where('id', $u['user']->id)->first(['two_factor_secret', 'two_factor_recovery_codes']);
    expect($raw->two_factor_secret)->not->toContain($secret)
        ->and((string) $raw->two_factor_recovery_codes)->not->toContain($codes[0]);
});

it('signs in in two steps; a code works once', function (): void {
    $u = tfUser();
    [$secret] = tfEnable($u);
    $this->travel(Totp::PERIOD)->seconds(); // past the step used to confirm

    $challenge = tfLogin($u['user']);
    $code = Totp::code($secret, Totp::step(now()->getTimestamp()));
    test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => $challenge, 'code' => $code, 'device_name' => 't'])
        ->assertOk()->assertJsonPath('user.id', $u['user']->id)->assertJsonPath('user.two_factor', true)->assertJsonStructure(['token']);

    // the challenge is spent, and so is the code
    test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => $challenge, 'code' => $code])->assertStatus(410)->assertJsonPath('code', 'two-factor-challenge-expired');
    test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => tfLogin($u['user']), 'code' => $code, 'device_name' => 't'])->assertUnprocessable();
});

it('takes each recovery code once', function (): void {
    $u = tfUser();
    [, $codes] = tfEnable($u);

    test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => tfLogin($u['user']), 'code' => strtoupper($codes[0]), 'device_name' => 't'])->assertOk();
    test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => tfLogin($u['user']), 'code' => $codes[0], 'device_name' => 't'])->assertUnprocessable();
    test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => tfLogin($u['user']), 'code' => $codes[1], 'device_name' => 't'])->assertOk();
});

it('ends a challenge after 5 wrong codes, and locks the account\'s codes after 10', function (): void {
    $u = tfUser();
    [$secret] = tfEnable($u);

    $challenge = tfLogin($u['user']);
    for ($i = 0; $i < TwoFactor::CHALLENGE_TRIES; $i++) {
        test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => $challenge, 'code' => '000000'])->assertUnprocessable();
    }
    test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(410);

    $challenge = tfLogin($u['user']);
    for ($i = 0; $i < TwoFactor::ACCOUNT_TRIES - TwoFactor::CHALLENGE_TRIES; $i++) {
        test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => $challenge, 'code' => '000000'])->assertUnprocessable();
    }
    // even a right code waits now
    $this->travel(Totp::PERIOD)->seconds();
    test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => tfLogin($u['user']), 'code' => Totp::code($secret, Totp::step(now()->getTimestamp()))])
        ->assertStatus(429)->assertJsonPath('code', 'two-factor-locked');
});

it('needs the password and a code to turn it off, and the password for new recovery codes', function (): void {
    $u = tfUser();
    [$secret, $old] = tfEnable($u);

    inboxAs($u['headers'])->postJson('/v1/auth/two-factor/recovery-codes', ['password' => 'wrong'])->assertUnprocessable();
    $new = inboxAs($u['headers'])->postJson('/v1/auth/two-factor/recovery-codes', ['password' => TF_PASSWORD])->assertOk()->json('data.recovery_codes');
    expect($new)->toHaveCount(10)->not->toContain($old[0]);
    test()->postJson('/v1/auth/two-factor/challenge', ['challenge' => tfLogin($u['user']), 'code' => $old[0]])->assertUnprocessable();

    inboxAs($u['headers'])->deleteJson('/v1/auth/two-factor', ['password' => TF_PASSWORD, 'code' => '000000'])->assertUnprocessable();
    inboxAs($u['headers'])->deleteJson('/v1/auth/two-factor', ['password' => 'wrong', 'code' => $new[0]])->assertUnprocessable();
    inboxAs($u['headers'])->deleteJson('/v1/auth/two-factor', ['password' => TF_PASSWORD, 'code' => $new[0]])->assertNoContent();

    app('auth')->forgetGuards();
    test()->flushHeaders()->postJson('/v1/auth/login', ['email' => $u['user']->email, 'password' => TF_PASSWORD, 'device_name' => 't'])->assertOk()->assertJsonPath('user.two_factor', false);
    inboxAs($u['headers'])->postJson('/v1/auth/two-factor/setup', ['password' => TF_PASSWORD])->assertOk(); // can start again
});

it('refuses setting up twice, and challenges that were never issued', function (): void {
    $u = tfUser();
    tfEnable($u);
    inboxAs($u['headers'])->postJson('/v1/auth/two-factor/setup', ['password' => TF_PASSWORD])->assertStatus(409)->assertJsonPath('code', 'two-factor-enabled');

    app('auth')->forgetGuards();
    test()->flushHeaders()->postJson('/v1/auth/two-factor/challenge', ['challenge' => str_repeat('a', 64), 'code' => '123456'])->assertStatus(410);
    test()->postJson('/v1/auth/two-factor/setup', ['password' => TF_PASSWORD])->assertUnauthorized();
});

it('takes the browser\'s language after the code, not before, for someone who never set one (#89)', function (): void {
    $u = tfUser();
    [, $codes] = tfEnable($u);
    Catalog::table('users')->where('id', $u['user']->id)->update(['locale' => 'ar', 'locale_set_at' => null]);

    $challenge = tfLogin($u['user']); // the password step alone changes nothing
    expect($u['user']->fresh()?->locale_set_at)->toBeNull();

    test()->withHeader('Accept-Language', 'en-US,en;q=0.9')
        ->postJson('/v1/auth/two-factor/challenge', ['challenge' => $challenge, 'code' => $codes[0], 'device_name' => 't'])
        ->assertOk()->assertJsonPath('user.locale', 'en');
    expect($u['user']->fresh()?->locale)->toBe('en')->and($u['user']->fresh()?->locale_set_at)->not->toBeNull();
});
