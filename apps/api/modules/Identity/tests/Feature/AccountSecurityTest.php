<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Identity\Domain\Totp;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;
use Modules\Identity\Infrastructure\Notifications\ConfirmNewEmail;

/*
 * Your own account (S1, S2): name, password while signed in, email with a confirmed new address, other devices, the
 * recovery codes left.
 */
const AS_PASSWORD = 'Account-pass-123';

/** @return array{user: User, headers: array<string, string>, token: string} */
function acctUser(string $email = 'nadine@example.com'): array
{
    $user = User::factory()->create(['password' => AS_PASSWORD, 'email' => $email]);
    $token = $user->createToken('this-device')->plainTextToken;

    return ['user' => $user, 'token' => $token, 'headers' => ['Authorization' => 'Bearer '.$token]];
}

beforeEach(function (): void {
    Notification::fake();
});

it('changes the name, tidied, and refuses an empty one', function (): void {
    $u = acctUser();
    inboxAs($u['headers'])->patchJson('/v1/auth/me', ['name' => "  Nadine \n  Farouk "])->assertOk()->assertJsonPath('user.name', 'Nadine Farouk');
    inboxAs($u['headers'])->patchJson('/v1/auth/me', ['name' => '   '])->assertUnprocessable();
    expect($u['user']->fresh()?->name)->toBe('Nadine Farouk');
});

it('changes the password with the current one, signs out the other devices only, and tells the person', function (): void {
    $u = acctUser();
    $other = $u['user']->createToken('phone')->plainTextToken;
    Catalog::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $u['user']->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);

    inboxAs($u['headers'])->postJson('/v1/auth/password', ['current_password' => 'wrong', 'password' => 'New-pass-4567', 'password_confirmation' => 'New-pass-4567'])
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');
    inboxAs($u['headers'])->postJson('/v1/auth/password', ['current_password' => AS_PASSWORD, 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    inboxAs($u['headers'])->postJson('/v1/auth/password', ['current_password' => AS_PASSWORD, 'password' => AS_PASSWORD, 'password_confirmation' => AS_PASSWORD])
        ->assertUnprocessable()->assertJsonValidationErrors('password');

    inboxAs($u['headers'])->postJson('/v1/auth/password', ['current_password' => AS_PASSWORD, 'password' => 'New-pass-4567', 'password_confirmation' => 'New-pass-4567'])
        ->assertOk()->assertJsonPath('data.signed_out', 2);
    // this device stays signed in, the other one is out
    inboxAs($u['headers'])->getJson('/v1/auth/me')->assertOk();
    inboxAs(['Authorization' => 'Bearer '.$other])->getJson('/v1/auth/me')->assertUnauthorized();
    expect(Catalog::table('sessions')->where('user_id', $u['user']->id)->count())->toBe(0)
        ->and(Catalog::table('platform_audit_events')->where('target_id', $u['user']->id)->where('action', 'user.password_reset')->count())->toBe(1);
    Notification::assertSentTo($u['user'], AccountNotice::class, fn (AccountNotice $n): bool => $n->kind === 'password_changed');

    app('auth')->forgetGuards();
    test()->flushHeaders()->postJson('/v1/auth/login', ['email' => $u['user']->email, 'password' => 'New-pass-4567', 'device_name' => 't'])->assertOk();
});

it('changes the email only once the new address confirms it, and tells the old one', function (): void {
    $u = acctUser();
    acctUser('taken@example.com');

    inboxAs($u['headers'])->postJson('/v1/auth/email/change', ['current_password' => 'wrong', 'email' => 'new@example.com'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
    inboxAs($u['headers'])->postJson('/v1/auth/email/change', ['current_password' => AS_PASSWORD, 'email' => 'Taken@Example.com'])->assertUnprocessable()->assertJsonValidationErrors('email');
    inboxAs($u['headers'])->postJson('/v1/auth/email/change', ['current_password' => AS_PASSWORD, 'email' => 'nadine@example.com'])->assertUnprocessable();

    inboxAs($u['headers'])->postJson('/v1/auth/email/change', ['current_password' => AS_PASSWORD, 'email' => 'New@Example.com'])
        ->assertStatus(202)->assertJsonPath('data.pending_email', 'new@example.com');
    $url = null;
    Notification::assertSentOnDemand(ConfirmNewEmail::class, function (ConfirmNewEmail $n, array $channels, object $notifiable) use (&$url): bool {
        $url = $n->url;

        return $notifiable->routes['mail'] === 'new@example.com';
    });
    Notification::assertSentTo($u['user'], AccountNotice::class, fn (AccountNotice $n): bool => $n->kind === 'email_change_requested');
    inboxAs($u['headers'])->getJson('/v1/auth/me')->assertJsonPath('user.email', 'nadine@example.com')->assertJsonPath('user.pending_email', 'new@example.com');
    // only the hash is kept
    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);
    $token = (string) $query['token'];
    expect($u['user']->fresh()?->pending_email_token)->toBe(hash('sha256', $token))->not->toBe($token);

    // a wrong or altered token changes nothing
    app('auth')->forgetGuards();
    test()->flushHeaders()->postJson('/v1/auth/email/confirm', ['token' => Str::random(48)])->assertUnprocessable()->assertJsonPath('code', 'email-link-invalid');
    test()->flushHeaders()->postJson('/v1/auth/email/confirm', ['token' => 'x'])->assertUnprocessable();

    // the link, without a session
    test()->flushHeaders()->postJson('/v1/auth/email/confirm', ['token' => $token])->assertOk()->assertJsonPath('data.email', 'new@example.com');
    $fresh = $u['user']->fresh();
    expect($fresh?->email)->toBe('new@example.com')->and($fresh?->hasVerifiedEmail())->toBeTrue()->and($fresh?->pending_email)->toBeNull()
        ->and(Catalog::table('platform_audit_events')->where('target_id', $u['user']->id)->where('action', 'user.email_changed')->count())->toBe(1);
    Notification::assertSentOnDemand(AccountNotice::class, fn (AccountNotice $n, array $c, object $to): bool => $n->kind === 'email_changed_self' && $to->routes['mail'] === 'nadine@example.com');
    // used once
    test()->flushHeaders()->postJson('/v1/auth/email/confirm', ['token' => $token])->assertUnprocessable();
});

it('lets a pending change expire or be cancelled', function (): void {
    $u = acctUser();
    $url = null;
    inboxAs($u['headers'])->postJson('/v1/auth/email/change', ['current_password' => AS_PASSWORD, 'email' => 'later@example.com'])->assertStatus(202);
    Notification::assertSentOnDemand(ConfirmNewEmail::class, function (ConfirmNewEmail $n) use (&$url): bool {
        $url = $n->url;

        return true;
    });
    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

    $this->travel(61)->minutes();
    inboxAs($u['headers'])->getJson('/v1/auth/me')->assertJsonPath('user.pending_email', null);
    app('auth')->forgetGuards();
    test()->flushHeaders()->postJson('/v1/auth/email/confirm', ['token' => (string) $query['token']])->assertUnprocessable();
    expect($u['user']->fresh()?->email)->toBe('nadine@example.com');

    inboxAs($u['headers'])->postJson('/v1/auth/email/change', ['current_password' => AS_PASSWORD, 'email' => 'later@example.com'])->assertStatus(202);
    inboxAs($u['headers'])->deleteJson('/v1/auth/email/change')->assertNoContent();
    expect($u['user']->fresh()?->pending_email_token)->toBeNull();
});

it('signs out every other device, never another person\'s', function (): void {
    $u = acctUser();
    $other = $u['user']->createToken('phone')->plainTextToken;
    $someone = acctUser('someone@example.com');

    inboxAs($u['headers'])->postJson('/v1/auth/sessions/sign-out-others')->assertOk()->assertJsonPath('data.signed_out', 1);
    inboxAs($u['headers'])->getJson('/v1/auth/me')->assertOk();
    inboxAs(['Authorization' => 'Bearer '.$other])->getJson('/v1/auth/me')->assertUnauthorized();
    inboxAs($someone['headers'])->getJson('/v1/auth/me')->assertOk();
});

it('shows how many recovery codes are left', function (): void {
    $u = acctUser();
    inboxAs($u['headers'])->getJson('/v1/auth/me')->assertJsonPath('user.recovery_codes_left', null);
    $secret = (string) inboxAs($u['headers'])->postJson('/v1/auth/two-factor/setup', ['password' => AS_PASSWORD])->assertOk()->json('data.secret');
    inboxAs($u['headers'])->postJson('/v1/auth/two-factor/confirm', ['code' => Totp::code($secret, Totp::step(now()->getTimestamp()))])->assertOk();
    inboxAs($u['headers'])->getJson('/v1/auth/me')->assertJsonPath('user.recovery_codes_left', 10)->assertJsonMissingPath('user.pending_email_token');
});

it('needs a session for everything but the link', function (): void {
    app('auth')->forgetGuards();
    test()->flushHeaders()->postJson('/v1/auth/password', [])->assertUnauthorized();
    test()->flushHeaders()->postJson('/v1/auth/email/change', [])->assertUnauthorized();
    test()->flushHeaders()->deleteJson('/v1/auth/email/change')->assertUnauthorized();
    test()->flushHeaders()->postJson('/v1/auth/sessions/sign-out-others')->assertUnauthorized();
});
