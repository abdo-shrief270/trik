<?php

declare(strict_types=1);

namespace Modules\Identity\Application;

use App\Support\Http\Device;
use App\Support\Sharding\Catalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Identity\Infrastructure\Notifications\AccountNotice;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * "New sign-in to your account" (E12): remembers the devices an account signed in from, and emails its owner when one it
 * didn't use in the last 90 days signs in. A browser is known by a random id in its own cookie; one without the cookie
 * (cleared, private window) by its browser and network; an app by the device name it signs in with. Only hashes are kept.
 *
 * Never for the first sign-in Trik sees on an account: neither signing up nor the first time after it, nor an account
 * older than this table. A device that was told about is known from then on, so it can't cause a second email.
 * An account gets at most 5 of these emails in 24 hours.
 * `trik.sign_in_notices` turns the email on; devices are remembered either way, so turning it on doesn't write to everyone.
 */
final class SignInDevices
{
    public const string COOKIE = 'trik_device';

    public const int KNOWN_DAYS = 90;

    /** Per account: a client that never keeps its cookie can't grow the table. */
    private const int KEPT = 50;

    /** Emails an account gets in 24 hours: whoever has the password can't flood its owner by changing browser each time. */
    private const int TOLD_A_DAY = 5;

    private const int COOKIE_MINUTES = 60 * 24 * 400; // the longest browsers allow

    /** @param bool $signedUp the session that signing up starts: the device is remembered, but it isn't a sign-in yet */
    public function record(User $user, Request $request, bool $byToken, bool $signedUp, bool $twoFactor): void
    {
        [$known, $store] = $byToken ? $this->app($user, $request) : $this->browser($user, $request);

        Catalog::transaction(function () use ($user, $request, $known, $store, $signedUp, $twoFactor): void {
            User::query()->whereKey($user->id)->lockForUpdate()->value('id'); // two sign-ins at once: one email
            $devices = fn () => Catalog::table('identity_sign_in_devices')->where('user_id', $user->id);
            $signedInBefore = $devices()->where('signed_in', true)->exists();
            $seen = $devices()->whereIn('device_hash', $known)->where('last_seen_at', '>=', now()->subDays(self::KNOWN_DAYS))->exists();

            foreach ($store as $hash) {
                Catalog::connection()->statement(
                    'insert into identity_sign_in_devices (user_id, device_hash, signed_in, first_seen_at, last_seen_at) values (?, ?, ?, ?, ?)
                     on conflict (user_id, device_hash) do update set last_seen_at = excluded.last_seen_at, signed_in = identity_sign_in_devices.signed_in or excluded.signed_in',
                    [$user->id, $hash, $signedUp ? 'false' : 'true', now(), now()],
                );
            }
            $tell = ! $signedUp && $signedInBefore && ! $seen && (bool) config('trik.sign_in_notices')
                && $devices()->where('told_at', '>', now()->subDay())->count() < self::TOLD_A_DAY;
            if ($tell) {
                $devices()->where('device_hash', $store[0])->update(['told_at' => now()]);
            }
            // the newest always stays: it says the account signed in before
            Catalog::connection()->statement(
                'delete from identity_sign_in_devices d using (select device_hash, last_seen_at, row_number() over (order by last_seen_at desc, first_seen_at desc) as n
                 from identity_sign_in_devices where user_id = ?) r
                 where d.user_id = ? and d.device_hash = r.device_hash and (r.n > ? or (r.n > 1 and r.last_seen_at < ?))',
                [$user->id, $user->id, self::KEPT, now()->subDays(self::KNOWN_DAYS)],
            );

            if ($tell) {
                $notice = new AccountNotice('new_sign_in');
                ['browser' => $notice->browser, 'os' => $notice->os] = Device::of((string) $request->userAgent());
                $notice->twoFactor = $twoFactor;
                $user->notify($notice);
            }
        });
    }

    /** @return array{0: list<string>, 1: list<string>} the hashes to look for, and the ones to keep */
    private function browser(User $user, Request $request): array
    {
        $id = $request->cookies->get(self::COOKIE);
        if (is_string($id) && preg_match('/^[A-Za-z0-9]{40}$/', $id) === 1) {
            $known = $store = [self::cookieHash($user, $id)];
        } else {
            $id = Str::random(40);
            $network = IpUtils::anonymize((string) $request->ip());
            $known = self::hashes($user, 'browser', $request->userAgent()."\n".$network);
            $store = [$known[0], self::cookieHash($user, $id)];
        }
        Cookie::queue(Cookie::make(self::COOKIE, $id, self::COOKIE_MINUTES)); // again each time: it never runs out while in use

        return [$known, $store];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function app(User $user, Request $request): array
    {
        $device = Device::of((string) $request->userAgent());
        $known = self::hashes($user, 'app', implode("\n", [$request->string('device_name')->toString(), $device['browser'], $device['os']]));

        return [$known, [$known[0]]];
    }

    /** The cookie's id is random: a plain hash can't be guessed, and an APP_KEY rotation doesn't make every browser new. */
    private static function cookieHash(User $user, string $id): string
    {
        return hash('sha256', "cookie\n{$user->id}\n{$id}");
    }

    /**
     * Keyed: a name or a network could be guessed from a plain hash. With today's key first, then the previous ones
     * (after a rotation the device is still known).
     *
     * @return non-empty-list<string>
     */
    private static function hashes(User $user, string $kind, string $value): array
    {
        $keys = [(string) config('app.key'), ...array_values(array_filter((array) config('app.previous_keys', []), is_string(...)))];

        return array_map(fn (string $key): string => hash_hmac('sha256', "{$kind}\n{$user->id}\n{$value}", $key), $keys);
    }
}
