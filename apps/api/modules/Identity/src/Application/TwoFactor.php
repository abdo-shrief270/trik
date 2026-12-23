<?php

declare(strict_types=1);

namespace Modules\Identity\Application;

use App\Support\Cache\Durable;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Domain\Totp;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;

/**
 * Two-step sign-in with an authenticator app (#36). Rules:
 *  - turning it on, off, or making new recovery codes needs the password (and turning it off, a code too);
 *  - it's on only once a code from the app confirms the setup;
 *  - a code works once (the last time step used is kept), within one step of clock drift;
 *  - its owner is emailed when it is turned on or off (E12);
 *  - 10 recovery codes, shown once, stored as hashes, each usable once;
 *  - signing in with a password then needs a code: login hands out a 5-minute challenge, 5 tries, and codes are also
 *    limited per account (10 wrong codes in 15 minutes lock that account's codes for the rest).
 */
final class TwoFactor
{
    public const int RECOVERY_CODES = 10;

    public const int CHALLENGE_TTL = 300;

    public const int CHALLENGE_TRIES = 5;

    public const int ACCOUNT_TRIES = 10;

    /**
     * Starts setup: a new secret, not active until confirmed.
     *
     * @return array{secret: string, otpauth_url: string}
     */
    public function setup(User $user, string $password): array
    {
        $this->assertPassword($user, $password);

        if ($user->two_factor_confirmed_at !== null) {
            throw Problem::conflict('two-factor-enabled', 'Two-step sign-in is already on. Turn it off first to use another app.');
        }

        $secret = Totp::newSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_recovery_codes' => null, 'two_factor_last_step' => null])->save();

        return ['secret' => $secret, 'otpauth_url' => Totp::uri($secret, $user->email)];
    }

    /**
     * Turns it on with a code from the app. Returns the recovery codes (the only time they're shown).
     *
     * @return list<string>
     */
    public function confirm(User $user, string $code): array
    {
        return Catalog::transaction(function () use ($user, $code): array {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($user->two_factor_confirmed_at !== null) {
                throw Problem::conflict('two-factor-enabled', 'Two-step sign-in is already on.');
            }
            if ($user->two_factor_secret === null) {
                throw Problem::conflict('two-factor-not-started', 'Start the setup first.');
            }

            $step = $this->limited($user, fn () => Totp::verify((string) $user->two_factor_secret, $code, now()->getTimestamp()));
            if ($step === null) {
                throw ValidationException::withMessages(['code' => 'That code is not right. Check the time on your phone and try the newest code.']);
            }

            [$plain, $hashes] = self::recoveryCodes();
            $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step, 'two_factor_recovery_codes' => $hashes])->save();
            $user->notify(new AccountNotice('two_factor_on'));

            return $plain;
        });
    }

    /** Turns it off: the password and a code (or a recovery code). */
    public function disable(User $user, string $password, string $code): void
    {
        $this->assertPassword($user, $password);
        $this->assertEnabled($user);

        if (! $this->verify($user, $code)) {
            throw ValidationException::withMessages(['code' => 'That code is not right.']);
        }

        Catalog::transaction(function () use ($user): void {
            $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
            $user->notify(new AccountNotice('two_factor_off'));
        });
    }

    /**
     * New recovery codes; the old ones stop working.
     *
     * @return list<string>
     */
    public function regenerateRecoveryCodes(User $user, string $password): array
    {
        $this->assertPassword($user, $password);
        $this->assertEnabled($user);

        [$plain, $hashes] = self::recoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $hashes])->save();

        return $plain;
    }

    public function enabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null;
    }

    /** After a correct password: a one-use challenge to finish signing in with a code. */
    public function challenge(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        Durable::store()->put(self::challengeKey($token), ['user_id' => $user->id, 'tries' => 0], self::CHALLENGE_TTL);

        return $token;
    }

    /** Finishes signing in: the user, if the code (or a recovery code) is right. The challenge is then spent. */
    public function completeChallenge(string $token, string $code): User
    {
        $key = self::challengeKey($token);
        /** @var array{user_id: string, tries: int}|null $state */
        $state = Durable::store()->get($key);

        if ($state === null) {
            throw Problem::make(410, 'two-factor-challenge-expired', 'This sign-in expired. Enter your email and password again.');
        }

        $user = User::query()->find($state['user_id']);
        if ($user === null || ! $this->enabled($user)) {
            Durable::store()->forget($key);
            throw Problem::make(410, 'two-factor-challenge-expired', 'This sign-in expired. Enter your email and password again.');
        }

        if (! $this->verify($user, $code)) {
            $state['tries']++;
            $state['tries'] >= self::CHALLENGE_TRIES ? Durable::store()->forget($key) : Durable::store()->put($key, $state, self::CHALLENGE_TTL);

            throw ValidationException::withMessages(['code' => 'That code is not right.']);
        }

        Durable::store()->forget($key);

        return $user;
    }

    /** A code from the authenticator app only (no recovery codes), under the same one-use and per-account limits. */
    public function verifyAppCode(User $user, string $code): bool
    {
        if (! $this->enabled($user)) {
            return false;
        }

        return Catalog::transaction(function () use ($user, $code): bool {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            return $this->limited($fresh, function () use ($fresh, $code): bool {
                $step = Totp::verify((string) $fresh->two_factor_secret, $code, now()->getTimestamp(), $fresh->two_factor_last_step);
                if ($step === null) {
                    return false;
                }
                $fresh->forceFill(['two_factor_last_step' => $step])->save();

                return true;
            });
        });
    }

    /** A code from the app, or an unused recovery code (which is then spent). */
    private function verify(User $user, string $code): bool
    {
        return Catalog::transaction(function () use ($user, $code): bool {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            return $this->limited($fresh, function () use ($fresh, $code): bool {
                $step = Totp::verify((string) $fresh->two_factor_secret, $code, now()->getTimestamp(), $fresh->two_factor_last_step);
                if ($step !== null) {
                    $fresh->forceFill(['two_factor_last_step' => $step])->save();

                    return true;
                }

                $hash = hash('sha256', self::normaliseRecovery($code));
                $codes = $fresh->two_factor_recovery_codes ?? [];
                $left = array_values(array_filter($codes, fn (string $h): bool => ! hash_equals($h, $hash)));
                if (count($left) < count($codes)) {
                    $fresh->forceFill(['two_factor_recovery_codes' => $left])->save();

                    return true;
                }

                return false;
            });
        });
    }

    /**
     * Runs a code check under the per-account limit; a wrong code counts against it.
     *
     * @template T
     *
     * @param  callable(): T  $check
     * @return T
     */
    private function limited(User $user, callable $check): mixed
    {
        $key = 'two-factor:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::ACCOUNT_TRIES)) {
            throw Problem::make(429, 'two-factor-locked', 'Too many wrong codes. Wait 15 minutes, or use a recovery code later.');
        }

        $result = $check();
        if ($result === null || $result === false) {
            RateLimiter::hit($key, 900);
        }

        return $result;
    }

    private function assertPassword(User $user, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => 'That password is not right.']);
        }
    }

    private function assertEnabled(User $user): void
    {
        if (! $this->enabled($user)) {
            throw Problem::conflict('two-factor-disabled', 'Two-step sign-in is off.');
        }
    }

    /** @return array{0: list<string>, 1: list<string>} plain codes to show once, and their hashes to keep */
    private static function recoveryCodes(): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789'; // no 0/o, 1/l/i
        $plain = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $c = '';
            for ($j = 0; $j < 10; $j++) {
                $c .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $plain[] = substr($c, 0, 5).'-'.substr($c, 5);
        }

        return [$plain, array_map(fn (string $c): string => hash('sha256', self::normaliseRecovery($c)), $plain)];
    }

    private static function normaliseRecovery(string $code): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $code));
    }

    private static function challengeKey(string $token): string
    {
        return 'two-factor-challenge:'.hash('sha256', $token);
    }
}
