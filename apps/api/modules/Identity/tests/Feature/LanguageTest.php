<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Notification;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;
use Modules\Identity\Infrastructure\Notifications\QueuedResetPassword;
use Modules\Identity\Infrastructure\Notifications\QueuedVerifyEmail;

/** Each person's language (#89): chosen at sign-up or later, and used for the emails Trik sends them. */
function signUpIn(array $body = [], array $headers = []): User
{
    $r = test()->withHeaders($headers)->postJson('/v1/auth/register', [
        'name' => 'Mona', 'email' => 'mona-'.uniqid().'@example.com', 'password' => 'secret-pass-123',
        'password_confirmation' => 'secret-pass-123', 'workspace_name' => 'Mona Store', 'device_name' => 'test', ...$body,
    ]);
    $r->assertCreated();

    return User::query()->latest('created_at')->firstOrFail();
}

beforeEach(fn () => Notification::fake());

it('takes the language from the sign-up, else the browser, else Arabic', function (array $body, array $headers, string $locale): void {
    $user = signUpIn($body, $headers);

    expect($user->locale)->toBe($locale);
    Notification::assertSentTo($user, QueuedVerifyEmail::class, fn ($n, $channels, $to, $sentIn): bool => $sentIn === $locale);
})->with([
    // (the test client sends 'en-us' unless told otherwise)
    'no language header' => [[], ['Accept-Language' => ''], 'ar'],
    'an English browser' => [[], ['Accept-Language' => 'en-US,en;q=0.9'], 'en'],
    'an Arabic browser' => [[], ['Accept-Language' => 'ar-EG,ar;q=0.9,en;q=0.8'], 'ar'],
    'a French browser' => [[], ['Accept-Language' => 'fr-FR,fr;q=0.9'], 'ar'],
    'French then English' => [[], ['Accept-Language' => 'fr-FR,en;q=0.5'], 'en'],
    'chosen over the browser' => [['locale' => 'ar'], ['Accept-Language' => 'en'], 'ar'],
]);

it('refuses a language Trik does not have', function (): void {
    test()->postJson('/v1/auth/register', [
        'name' => 'Mona', 'email' => 'mona@example.com', 'password' => 'secret-pass-123', 'password_confirmation' => 'secret-pass-123',
        'workspace_name' => 'S', 'device_name' => 'test', 'locale' => 'fr',
    ])->assertUnprocessable()->assertJsonValidationErrors('locale');
});

it('lets a person change their language, and only that', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('t')->plainTextToken;

    test()->withToken($token)->getJson('/v1/auth/me')->assertOk()->assertJsonPath('user.locale', 'ar');
    test()->withToken($token)->patchJson('/v1/auth/me', ['locale' => 'en', 'email' => 'evil@example.com', 'email_verified_at' => null, 'name' => 'X'])
        ->assertOk()->assertJsonPath('user.locale', 'en')->assertJsonPath('user.email', $user->email)->assertJsonPath('user.name', $user->name);
    test()->withToken($token)->getJson('/v1/auth/me')->assertJsonPath('user.locale', 'en');

    test()->withToken($token)->patchJson('/v1/auth/me', ['locale' => 'de'])->assertUnprocessable()->assertJsonValidationErrors('locale');
    test()->withToken($token)->patchJson('/v1/auth/me', [])->assertUnprocessable();
    expect($user->fresh()?->locale)->toBe('en');
});

it('needs a signed-in person', function (): void {
    test()->patchJson('/v1/auth/me', ['locale' => 'en'])->assertUnauthorized();
});

it('writes the emails in the person\'s language', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $user->notify(new AccountNotice('two_factor_reset'));
    Notification::assertSentTo($user, AccountNotice::class, fn ($n, $channels, $to, $locale): bool => $locale === 'en');

    $user->forceFill(['locale' => 'ar'])->save();
    $user->sendPasswordResetNotification('token');
    Notification::assertSentTo($user, QueuedResetPassword::class, fn ($n, $channels, $to, $locale): bool => $locale === 'ar');

    // the texts themselves, as rendered in each language
    app()->setLocale('ar');
    $ar = (new QueuedVerifyEmail)->toMail($user);
    $arHtml = (string) $ar->render();
    $arNotice = (new AccountNotice('email_changed', 'new@example.com'))->toMail($user);
    app()->setLocale('en');
    $en = (new QueuedResetPassword('token'))->toMail($user);

    expect($ar->subject)->toBe('أكّد إيميلك على تريك')
        ->and($arHtml)->toContain('أكّد الإيميل')->toContain('مع التحية،')
        ->and($arNotice->introLines[0])->toContain('new@example.com')->toContain('دعم تريك')
        ->and($en->subject)->toBe('Reset your Trik password')
        ->and($en->introLines[0])->toBe('You asked to reset the password of your Trik account.');
});
