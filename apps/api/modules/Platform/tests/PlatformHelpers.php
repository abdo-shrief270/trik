<?php

declare(strict_types=1);

/* Helpers shared by the admin API feature tests (required, not a test file). */

use Illuminate\Support\Facades\Artisan;
use Modules\Identity\Domain\Totp;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Platform\Domain\PlatformRole;
use Tests\TestCase;

const PA_PASSWORD = 'Staff-pass-123';

/** A user with two-step sign-in on; staff with $role when given. @return array{user: User, secret: string} */
function paUser(?PlatformRole $role = PlatformRole::Admin, bool $twoFactor = true): array
{
    $secret = Totp::newSecret();
    $user = User::factory()->create(['password' => PA_PASSWORD]);
    if ($twoFactor) {
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => []])->save();
    }
    if ($role !== null) {
        expect(Artisan::call('trik:staff', ['action' => 'grant', 'email' => $user->email, 'role' => $role->value, '--by' => 'test']))->toBe(0);
    }

    return ['user' => $user, 'secret' => $secret];
}

function paCode(string $secret): string
{
    return Totp::code($secret, Totp::step(now()->getTimestamp()));
}

/** Signs in to the admin API; returns the bearer headers. */
function paSignIn(array $staff, array $extraHeaders = []): array
{
    app('auth')->forgetGuards();
    $token = test()->flushHeaders()->withHeaders($extraHeaders)->postJson('/v1/admin/session', [
        'email' => $staff['user']->email, 'password' => PA_PASSWORD, 'code' => paCode($staff['secret']),
    ])->assertCreated()->json('data.token');

    return ['Authorization' => "Bearer {$token}", ...$extraHeaders];
}

function paAs(array $headers): TestCase
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders($headers);
}
