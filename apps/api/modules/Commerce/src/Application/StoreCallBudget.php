<?php

declare(strict_types=1);

namespace Modules\Commerce\Application;

use Illuminate\Support\Facades\RateLimiter;

/** A per-store budget of calls a minute to the store's API; over it, the job is released instead of refused. */
final class StoreCallBudget
{
    /** @throws StoreCallFailed throttled, with the seconds until the next slot */
    public static function take(string $platform, string $storeId, int $perMinute): void
    {
        $key = "{$platform}-calls:{$storeId}";
        if (RateLimiter::tooManyAttempts($key, max(1, $perMinute))) {
            throw StoreCallFailed::throttled(RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);
    }
}
