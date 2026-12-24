<?php

declare(strict_types=1);

namespace Modules\StorePages\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The store pages' own limits: each counts one try, or refuses it with 429 and when to come back. The
 * count itself decides (Redis adds one at a time), so many requests at the same moment stay within it too.
 */
final class StoreLimits
{
    public static function hit(string $key, int $max, int $seconds): void
    {
        self::check($key, $max);
        if (RateLimiter::hit('store-pages:'.$key, $seconds) > max(1, $max)) {
            throw self::refused($key);
        }
    }

    /** Refuses when the limit is reached already, without counting. */
    public static function check(string $key, int $max): void
    {
        if (RateLimiter::tooManyAttempts('store-pages:'.$key, max(1, $max))) {
            throw self::refused($key);
        }
    }

    private static function refused(string $key): Problem
    {
        return new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many requests. Slow down and retry after Retry-After seconds.', [],
            ['Retry-After' => (string) max(1, RateLimiter::availableIn('store-pages:'.$key)), 'Cache-Control' => 'no-store']);
    }
}
