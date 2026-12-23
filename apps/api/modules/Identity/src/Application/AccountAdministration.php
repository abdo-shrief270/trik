<?php

declare(strict_types=1);

namespace Modules\Identity\Application;

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;

/**
 * What Trik staff can do to a user's account (#423, #424), for the Platform module. The Platform module checks the
 * permission, step-up and reason and audits; this class only does the change. Never reveals a secret.
 */
final class AccountAdministration
{
    /**
     * Signs the user out everywhere: every Sanctum token (admin ones too) and every web session. An email change waiting
     * for its link (S1) is dropped too: whoever is being signed out may have asked for it. Returns how many.
     */
    public function revokeSessions(string $userId): int
    {
        $tokens = Catalog::table('personal_access_tokens')->where('tokenable_id', $userId)->delete();
        $sessions = Catalog::table('sessions')->where('user_id', $userId)->delete();
        Catalog::table('users')->where('id', $userId)->whereNotNull('pending_email')->update(User::NO_PENDING_EMAIL);

        return $tokens + $sessions;
    }

    /** @return bool false when the email is already verified */
    public function resendVerification(string $userId): bool
    {
        $user = $this->user($userId);
        if ($user->email_verified_at !== null) {
            return false;
        }
        $user->sendEmailVerificationNotification();

        return true;
    }

    /** Turns two-step sign-in off (after the runbook's identity checks), signs the user out, and emails them. */
    public function resetTwoFactor(string $userId): void
    {
        Catalog::transaction(function () use ($userId): void {
            $user = $this->user($userId);
            $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
            $this->revokeSessions($userId);
            $user->notify(new AccountNotice('two_factor_reset'));
        });
    }

    /** A new email: unverified until the link sent there is used; the old address is told. Returns the old email. */
    public function changeEmail(string $userId, string $newEmail): string
    {
        $newEmail = mb_strtolower(trim($newEmail));
        if (User::query()->where('email', $newEmail)->where('id', '!=', $userId)->exists()) {
            throw new InvalidArgumentException('That email belongs to another account.');
        }

        return Catalog::transaction(function () use ($userId, $newEmail): string {
            $user = $this->user($userId);
            $old = $user->email;
            $user->forceFill(['email' => $newEmail, 'email_verified_at' => null, ...User::NO_PENDING_EMAIL])->save();
            $user->sendEmailVerificationNotification();
            Notification::route('mail', $old)->notify((new AccountNotice('email_changed', $newEmail))->to($user->name, $user->preferredLocale()));

            return $old;
        });
    }

    public function suspend(string $userId, string $reason): void
    {
        Catalog::transaction(function () use ($userId, $reason): void {
            $this->user($userId)->forceFill(['suspended_at' => now(), 'suspended_reason' => mb_substr($reason, 0, 500)])->save();
            $this->revokeSessions($userId);
        });
    }

    public function reactivate(string $userId): void
    {
        $this->user($userId)->forceFill(['suspended_at' => null, 'suspended_reason' => null])->save();
    }

    /** @return array{suspended_at: string|null, suspended_reason: string|null} */
    public function suspension(string $userId): array
    {
        $user = $this->user($userId);

        return ['suspended_at' => $user->suspended_at?->toIso8601String(), 'suspended_reason' => $user->suspended_reason];
    }

    /** The account-wide sign-in limiter's key (LoginRequest: 20 failures an hour, any IP). */
    public static function signInLockKey(string $email): string
    {
        return 'login-account:'.sha1(Str::lower($email));
    }

    /**
     * Ends a sign-in lock now (ui-refresh H7): clears the account-wide limiter and its mirror on the user
     * (`sign_in_locked_until`). Returns whether the account was locked. The per-IP limiter (5 a minute) is left alone.
     */
    public function unlockSignIn(string $userId): bool
    {
        $user = $this->user($userId);
        $key = self::signInLockKey($user->email);
        $locked = RateLimiter::tooManyAttempts($key, 20) || ($user->sign_in_locked_until !== null && $user->sign_in_locked_until->isFuture());
        RateLimiter::clear($key);
        $user->forceFill(['sign_in_locked_until' => null])->save();

        return $locked;
    }

    private function user(string $userId): User
    {
        return User::query()->find($userId) ?? throw new InvalidArgumentException('No such user.');
    }
}
