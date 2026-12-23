<?php

declare(strict_types=1);

namespace App\Support\Cache;

use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * An answer kept for a few seconds that a whole team asks for at the same moment (the inbox's counts, the board's
 * numbers): when it runs out, one request computes it and the others wait for that one instead of running the same
 * queries beside it. Only for numbers that may be seconds old: never for security state (Generational).
 */
final class BriefAnswer
{
    /** How long a request waits for the one computing before it computes for itself. */
    private const int WAIT_SECONDS = 3;

    /**
     * @template T
     *
     * @param  Closure(): T  $compute
     * @return T
     */
    public static function remember(string $key, int $seconds, Closure $compute): mixed
    {
        /** @var T|null $kept */
        $kept = Cache::get($key);
        if ($kept !== null) {
            return $kept;
        }
        $lock = Cache::lock($key.':computing', 10);
        if ($lock instanceof Lock) {
            $lock->betweenBlockedAttemptsSleepFor(20); // ms; the default 250 is longer than the answer takes
        }
        try {
            /** @var T */
            return $lock->block(self::WAIT_SECONDS, fn (): mixed => Cache::remember($key, $seconds, $compute));
        } catch (LockTimeoutException) {
            return $compute();
        }
    }
}
