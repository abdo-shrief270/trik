<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Sharding\OnCatalog;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Modules\Identity\Infrastructure\Factories\UserFactory;
use Modules\Identity\Infrastructure\Notifications\QueuedResetPassword;
use Modules\Identity\Infrastructure\Notifications\QueuedVerifyEmail;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property list<string>|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property int|null $two_factor_last_step
 * @property Carbon|null $suspended_at set by Trik staff (#423): sign-in refused
 * @property string|null $suspended_reason
 * @property 'ar'|'en' $locale the person's language (#89): the app and the emails sent to them
 * @property Carbon|null $locale_set_at when it was set (sign-up, a choice, or the browser once: BrowserLocale)
 * @property 'gregorian'|'hijri'|null $calendar how the apps show dates to them (#296); null = the workspace's
 * @property string|null $last_workspace_id the workspace they last opened (#290), the switcher's server fallback
 * @property Carbon|null $sign_in_locked_until the account-wide sign-in lock's end, mirrored for Trik HQ (ui-refresh H6)
 * @property string|null $pending_email a new email waiting for its link (S1)
 * @property string|null $pending_email_token the SHA-256 of that link's token
 * @property Carbon|null $pending_email_expires_at
 */
final class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail
{
    use EncryptedAtRest;
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasUuids;
    use \Illuminate\Auth\MustVerifyEmail;
    use Notifiable;
    use OnCatalog;

    /** Locales a person can choose (#89). */
    public const array LOCALES = ['ar', 'en'];

    public const array CALENDARS = ['gregorian', 'hijri'];

    /**
     * No email change waiting (S1): what every password change, sign-out by support or new email sets, so a link asked
     * for by someone who had the password stops working once the account is taken back.
     */
    public const array NO_PENDING_EMAIL = ['pending_email' => null, 'pending_email_token' => null, 'pending_email_expires_at' => null];

    protected $fillable = ['name', 'email', 'password', 'locale'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step', 'pending_email_token', 'sign_in_locked_until'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_step' => 'integer',
            'suspended_at' => 'datetime',
            'locale_set_at' => 'datetime',
            'sign_in_locked_until' => 'datetime',
            'pending_email_expires_at' => 'datetime',
        ];
    }

    /** Notifications and mail to this person are written in their language (Laravel applies it when sending). */
    public function preferredLocale(): string
    {
        return in_array($this->locale ?? null, self::LOCALES, true) ? $this->locale : 'ar';
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new QueuedVerifyEmail);
    }

    /** @param  string  $token */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new QueuedResetPassword($token, (string) request()->userAgent()));
    }
}
