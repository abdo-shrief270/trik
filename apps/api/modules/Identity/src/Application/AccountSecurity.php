<?php

declare(strict_types=1);

namespace Modules\Identity\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Identity\Application\Events\EmailChanged;
use Modules\Identity\Application\Events\PasswordChanged;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;
use Modules\Identity\Infrastructure\Notifications\ConfirmNewEmail;

/**
 * A signed-in person's own account security (S1, S2):
 *  - change the password: the current one first; every other device and browser is signed out, the current one stays;
 *  - change the email: the password first, then a link to the new address (only its token's hash is kept, an hour);
 *    the old address is told at once and again when it changes. Until the link is used nothing changes; using it makes
 *    the new address the sign-in email, already verified (the link proved it);
 *  - sign out every other device and browser.
 * Mail goes from the queue after commit (never in the request); the platform audit records password and email changes
 * (Platform listens to the events, inside the transaction).
 */
final class AccountSecurity
{
    public const int EMAIL_LINK_MINUTES = 60;

    public function changePassword(User $user, string $current, string $new, ?int $currentTokenId, ?string $currentSessionId): int
    {
        $this->assertPassword($user, $current);
        if (Hash::check($new, $user->password)) {
            throw Problem::invalid(['password' => ['Choose a password different from the current one.']]);
        }

        return Catalog::transaction(function () use ($user, $new, $currentTokenId, $currentSessionId): int {
            $user->forceFill(['password' => $new, 'remember_token' => Str::random(60)])->save();
            $signedOut = $this->signOutOthers($user, $currentTokenId, $currentSessionId);
            event(new PasswordChanged($user->id));
            $user->notify(new AccountNotice('password_changed'));

            return $signedOut;
        });
    }

    public function requestEmailChange(User $user, string $password, string $email): string
    {
        $this->assertPassword($user, $password);
        $email = mb_strtolower(trim($email));
        if ($email === mb_strtolower($user->email)) {
            throw Problem::invalid(['email' => ['This is already your email.']]);
        }
        if (User::query()->where('email', $email)->where('id', '!=', $user->id)->exists()) {
            // the same message a sign-up gets for a taken address (the email field is unique): nothing more
            throw Problem::invalid(['email' => ['This email belongs to another account.']]);
        }
        $token = Str::random(48);
        Catalog::transaction(function () use ($user, $email, $token): void {
            $user->forceFill([
                'pending_email' => $email,
                'pending_email_token' => hash('sha256', $token),
                'pending_email_expires_at' => now()->addMinutes(self::EMAIL_LINK_MINUTES),
            ])->save();
            $url = rtrim((string) config('app.frontend_url'), '/').'/account/email/confirm?'.http_build_query(['token' => $token]);
            Notification::route('mail', $email)->notify((new ConfirmNewEmail($url, self::EMAIL_LINK_MINUTES))->locale($user->preferredLocale()));
            $user->notify(new AccountNotice('email_change_requested', $email));
        });

        return $email;
    }

    public function cancelEmailChange(User $user): void
    {
        $user->forceFill(['pending_email' => null, 'pending_email_token' => null, 'pending_email_expires_at' => null])->save();
    }

    /** Uses the link's token: the new email, or a 422 `email-link-invalid` (unknown, used, or past its hour). */
    public function confirmEmailChange(string $token): User
    {
        $invalid = fn (): Problem => Problem::unprocessable('email-link-invalid', 'This link is not valid any more. Ask for a new one in Settings.');
        if (preg_match('/^[A-Za-z0-9]{48}$/', $token) !== 1) {
            throw $invalid();
        }

        return Catalog::transaction(function () use ($token, $invalid): User {
            $user = User::query()->where('pending_email_token', hash('sha256', $token))->lockForUpdate()->first();
            if ($user === null || $user->pending_email === null || $user->pending_email_expires_at === null || ! $user->pending_email_expires_at->isFuture()) {
                throw $invalid();
            }
            $new = $user->pending_email;
            if (User::query()->where('email', $new)->where('id', '!=', $user->id)->exists()) {
                $this->cancelEmailChange($user);

                throw Problem::invalid(['email' => ['This email belongs to another account.']]);
            }
            $old = $user->email;
            $user->forceFill(['email' => $new, 'email_verified_at' => now(), 'pending_email' => null, 'pending_email_token' => null, 'pending_email_expires_at' => null])->save();
            event(new EmailChanged($user->id));
            Notification::route('mail', $old)->notify((new AccountNotice('email_changed_self', $new))->locale($user->preferredLocale()));

            return $user;
        });
    }

    /** Every token and browser session of the person but the current ones. Returns how many were signed out. */
    public function signOutOthers(User $user, ?int $currentTokenId, ?string $currentSessionId): int
    {
        $tokens = Catalog::table('personal_access_tokens')->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id)
            ->when($currentTokenId !== null, fn ($q) => $q->where('id', '!=', $currentTokenId))->delete();
        $sessions = Catalog::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)
            ->when($currentSessionId !== null, fn ($q) => $q->where('id', '!=', $currentSessionId))->delete();

        return $tokens + $sessions;
    }

    /** How many unused recovery codes are left; null without two-step sign-in, or when they can't be read. */
    public static function recoveryCodesLeft(User $user): ?int
    {
        if ($user->two_factor_confirmed_at === null) {
            return null;
        }
        try {
            return count($user->two_factor_recovery_codes ?? []);
        } catch (\Throwable) {
            return null; // a value no key reads (UnreadableSecret): the screen shows nothing rather than a 500
        }
    }

    private function assertPassword(User $user, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw Problem::invalid(['current_password' => ['The password is not right.']]);
        }
    }
}
