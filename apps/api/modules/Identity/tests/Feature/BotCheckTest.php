<?php

declare(strict_types=1);

use App\Support\BotCheck\BotCheck;
use App\Support\BotCheck\BotCheckUnavailable;
use App\Support\BotCheck\FakeBotCheck;
use App\Support\BotCheck\TurnstileBotCheck;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\QueuedResetPassword;

/*
 * Bot protection on sign-up and password reset (#364): Cloudflare Turnstile, behind TURNSTILE_ENABLED and a secret key.
 * The real check calls Cloudflare: here a fake decides (FakeBotCheck), and TurnstileBotCheck is checked against a
 * faked siteverify.
 */

beforeEach(function (): void {
    Notification::fake();
    $this->bots = new FakeBotCheck;
    app()->instance(BotCheck::class, $this->bots);
});

function botSignUp(array $extra = []): TestResponse
{
    return test()->postJson('/v1/auth/register', ['name' => 'Mona Adel', 'email' => 'mona@example.com', 'password' => 'secret-pass-123',
        'password_confirmation' => 'secret-pass-123', 'workspace_name' => 'Mona Store', 'device_name' => 'test', ...$extra]);
}

it('changes nothing while it is off (the default), or on without a secret key', function (): void {
    botSignUp()->assertCreated();
    config(['services.turnstile.enabled' => true, 'services.turnstile.secret_key' => '']);
    $this->postJson('/v1/auth/forgot-password', ['email' => 'mona@example.com'])->assertOk();

    expect($this->bots->checked)->toBe([]);
});

it('refuses a sign-up without a good token before anything else is checked or created', function (): void {
    config(['services.turnstile.enabled' => true, 'services.turnstile.secret_key' => 'test-secret']);
    User::factory()->create(['email' => 'taken@example.com']);

    botSignUp()->assertUnprocessable()->assertJsonPath('code', 'bot-check-failed');
    botSignUp(['cf-turnstile-response' => 'robot'])->assertUnprocessable()->assertJsonPath('code', 'bot-check-failed');
    botSignUp(['cf-turnstile-response' => ['pass']])->assertUnprocessable()->assertJsonPath('code', 'bot-check-failed');
    botSignUp(['cf-turnstile-response' => str_repeat('a', 2049)])->assertUnprocessable()->assertJsonPath('code', 'bot-check-failed');
    // a taken email is not revealed to a script that fails the check
    botSignUp(['email' => 'taken@example.com'])->assertUnprocessable()->assertJsonPath('code', 'bot-check-failed');
    // a token made for another form doesn't count here
    botSignUp(['cf-turnstile-response' => 'pass:forgot_password'])->assertUnprocessable();
    expect(User::query()->where('email', 'mona@example.com')->exists())->toBeFalse();

    botSignUp(['cf-turnstile-response' => 'pass:register'])->assertCreated();
    expect(end($this->bots->checked))->toMatchArray(['token' => 'pass:register', 'action' => 'register', 'ip' => '127.0.0.1']);
});

it('checks the password reset form too, and fails closed when Cloudflare does not answer', function (): void {
    config(['services.turnstile.enabled' => true, 'services.turnstile.secret_key' => 'test-secret']);
    $user = User::factory()->create(['email' => 'mona@example.com']);

    $this->postJson('/v1/auth/forgot-password', ['email' => 'mona@example.com'])->assertUnprocessable()->assertJsonPath('code', 'bot-check-failed');
    $this->postJson('/v1/auth/forgot-password', ['email' => 'mona@example.com', 'cf-turnstile-response' => 'unavailable'])
        ->assertStatus(503)->assertJsonPath('code', 'bot-check-unavailable');
    Notification::assertNothingSent();

    $this->postJson('/v1/auth/forgot-password', ['email' => 'mona@example.com', 'cf-turnstile-response' => 'pass'])->assertOk();
    Notification::assertSentTo($user, QueuedResetPassword::class);
    expect(end($this->bots->checked)['action'])->toBe('forgot_password');
});

it('asks Cloudflare siteverify with the secret, the token and the address', function (): void {
    config(['services.turnstile.secret_key' => 'test-secret']);
    Http::fake([TurnstileBotCheck::URL => Http::sequence()
        ->push(['success' => true, 'action' => 'register'])
        ->push(['success' => true, 'action' => 'forgot_password'])
        ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])
        ->push([], 502)]);
    $check = new TurnstileBotCheck;

    expect($check->verify('tok-1', '198.51.100.7', 'register'))->toBeTrue()
        ->and($check->verify('tok-2', null, 'register'))->toBeFalse() // made for another form
        ->and($check->verify('tok-3', null, 'register'))->toBeFalse();
    expect(fn () => $check->verify('tok-4', null, 'register'))->toThrow(BotCheckUnavailable::class);

    Http::assertSent(fn (Request $r): bool => $r->url() === TurnstileBotCheck::URL
        && $r['secret'] === 'test-secret' && $r['response'] === 'tok-1' && $r['remoteip'] === '198.51.100.7');
});
