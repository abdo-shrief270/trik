<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;
use Modules\Identity\Infrastructure\Notifications\QueuedResetPassword;

it('emails a reset link to the web app without revealing whether the account exists', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email' => 'mona@example.com']);

    $this->postJson('/v1/auth/forgot-password', ['email' => 'mona@example.com'])->assertOk();
    $this->postJson('/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk();

    Notification::assertSentTo($user, QueuedResetPassword::class, function (QueuedResetPassword $n) use ($user): bool {
        $url = $n->toMail($user)->actionUrl;

        return str_starts_with($url, 'http://localhost:3000/reset-password?token=');
    });
});

it('resets the password and signs out every device', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email' => 'mona@example.com']);
    $user->createToken('old phone');

    $this->postJson('/v1/auth/forgot-password', ['email' => 'mona@example.com']);

    $token = null;
    Notification::assertSentTo($user, QueuedResetPassword::class, function (QueuedResetPassword $n) use (&$token): bool {
        $token = $n->token;

        return true;
    });

    $this->postJson('/v1/auth/reset-password', [
        'token' => $token,
        'email' => 'mona@example.com',
        'password' => 'brand-new-pass-1',
        'password_confirmation' => 'brand-new-pass-1',
    ])->assertOk();

    expect(Hash::check('brand-new-pass-1', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);
    // and the account's own address hears of it
    Notification::assertSentTo($user, AccountNotice::class, fn (AccountNotice $n, array $channels): bool => $n->kind === 'password_reset' && $channels === ['mail'] && $n->afterCommit === true);
    Notification::assertSentTimes(AccountNotice::class, 1);
});

it('rejects an invalid reset token', function (): void {
    Notification::fake();
    User::factory()->create(['email' => 'mona@example.com']);

    $this->postJson('/v1/auth/reset-password', [
        'token' => 'bogus', 'email' => 'mona@example.com',
        'password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1',
    ])->assertJsonValidationErrors('email');
    Notification::assertNothingSent();
});

it('resets the password also when the notice can\'t be queued, and the link works once', function (): void {
    config(['queue.connections.down' => ['driver' => 'redis', 'connection' => 'down', 'queue' => 'default'],
        'database.redis.down' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0], 'queue.default' => 'down']);
    $user = User::factory()->create(['email' => 'mona@example.com']);
    $body = ['token' => Password::createToken($user), 'email' => 'mona@example.com', 'password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1'];

    $this->postJson('/v1/auth/reset-password', $body)->assertOk();
    expect(Hash::check('brand-new-pass-1', $user->fresh()->password))->toBeTrue();
    $this->postJson('/v1/auth/reset-password', $body)->assertJsonValidationErrors('email');
});

it('answers a reset for an unknown address as it answers a bad link', function (): void {
    User::factory()->create(['email' => 'mona@example.com']);
    $answer = fn (string $email): array => $this->postJson('/v1/auth/reset-password', ['token' => 'bogus', 'email' => $email,
        'password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1'])->assertUnprocessable()->json('errors');
    expect($answer('nobody@example.com'))->toBe($answer('mona@example.com'));
});

it('answers a request for a link the same way when the queue is down, whether or not the address has an account', function (): void {
    config(['queue.connections.down' => ['driver' => 'redis', 'connection' => 'down', 'queue' => 'default'],
        'database.redis.down' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0], 'queue.default' => 'down']);
    User::factory()->create(['email' => 'mona@example.com']);
    $answer = fn (string $email): array => $this->postJson('/v1/auth/forgot-password', ['email' => $email])->assertOk()->json();

    expect($answer('mona@example.com'))->toBe($answer('nobody@example.com'));
});

it('takes longer over every answer than checking a password hash does, so the time tells nothing either', function (): void {
    // a bcrypt hash of cost 12 takes about 200 ms, the framework's own box: an address with an account answered later
    expect(config('auth.timebox_duration'))->toBeGreaterThanOrEqual(500_000);
});
