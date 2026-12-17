<?php

declare(strict_types=1);

namespace App\Support\Developer;

use Illuminate\Support\Str;

/**
 * API keys as secrets (store keys #121, developer keys #286): `<prefix>_<8 hex>_<40 random>`. Only the SHA-256 is kept
 * (a 40-character random part can't be guessed back from a plain hash), looked up by its hash, then compared again in
 * constant time. The first part (`trk_live_1a2b3c4d`) is stored in clear so people can tell keys apart.
 */
final class ApiKeySecret
{
    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    /** Constant-time: the stored hash and the presented key's. */
    public static function matches(string $storedHash, string $key): bool
    {
        return hash_equals($storedHash, self::hash($key));
    }

    /** @return array{0: string, 1: string} the visible prefix and the full key */
    public static function generate(string $kind): array
    {
        $prefix = $kind.'_'.bin2hex(random_bytes(4));

        return [$prefix, $prefix.'_'.Str::random(40)];
    }

    /** A plausible key of one of these kinds, before any lookup (refuses junk cheaply). */
    public static function wellFormed(string $key, string ...$kinds): bool
    {
        $alternatives = implode('|', array_map(fn (string $k): string => preg_quote($k, '/'), $kinds));

        return preg_match('/^(?:'.$alternatives.')_[0-9a-f]{8}_[A-Za-z0-9]{40}$/', $key) === 1;
    }
}
