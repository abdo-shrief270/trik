<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use Modules\Contacts\Application\TombstoneKeys;
use Modules\Platform\Domain\AlertLevel;

/**
 * `secrets.tombstone_key`: production has no usable TOMBSTONE_KEY (empty, or shorter than 32 bytes), so no customer
 * erasure can finish (the "do not message" tombstones refuse to be written without it: Contacts' OptOutTombstones), or a
 * TOMBSTONE_PREVIOUS_KEYS entry is too short to be used (its tombstones stop matching), or the one-time legacy APP_KEY
 * fallback (TOMBSTONE_LEGACY_APP_KEY) is on: it is never left on silently (docs/runbooks/app-key-rotation.md,
 * "Tombstone key": check with the re-key dry run, then turn it off). From the configuration only: no database read,
 * never a key's value. Only in production (elsewhere a default key is derived: no keys).
 *
 * Email and the alert URL only for now: HQ's Health list leaves this family out (PlatformAlerts::snapshot) until the
 * admin app knows it (its families are an enum in the contract).
 */
final class TombstoneKeySource extends OpsSource
{
    public const string KEY = 'secrets.tombstone_key';

    public function family(): string
    {
        return self::KEY;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return app()->isProduction() ? [self::KEY] : [];
    }

    /** @return array<string, array<string, mixed>> */
    public function read(): array
    {
        $s = TombstoneKeys::status();

        return [self::KEY => ['key_set' => $s['key_set'], 'key_usable' => $s['key_usable'], 'key_error' => $s['key_error'], 'previous_invalid' => $s['previous_invalid'], 'legacy_fallback' => $s['legacy_fallback']]];
    }

    /** @param array<string, mixed> $reading */
    public function rule(string $key, AlertLevel $current, array $reading): AlertLevel
    {
        return ($reading['key_usable'] ?? false) !== true || (int) ($reading['previous_invalid'] ?? 0) > 0 || ($reading['legacy_fallback'] ?? false) === true
            ? AlertLevel::Alert : AlertLevel::Ok;
    }

    /** A fixed configuration recovers as soon as it is read: no hold. */
    public function holdSeconds(string $key): int
    {
        return 0;
    }

    /**
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    public function present(array $reading): array
    {
        return [
            'key_set' => ($reading['key_set'] ?? false) === true,
            'key_usable' => ($reading['key_usable'] ?? false) === true,
            'previous_invalid' => (int) ($reading['previous_invalid'] ?? 0),
            'legacy_fallback' => ($reading['legacy_fallback'] ?? false) === true,
        ];
    }
}
