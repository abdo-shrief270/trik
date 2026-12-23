<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The workspaces whose last back-in-stock run stopped at the per-run cap (`selling.stock_alerts_per_run`) with more alerts
 * due: the next five-minute run of `selling:stock-alerts` queues them again (review follow-up), instead of leaving them to
 * the next full sweep (up to 30 minutes), since between full sweeps only products changed since the last run are asked
 * about. Kept in the cache (ids only); with the cache down the full sweep still picks them up.
 */
final class StockAlertsCarry
{
    private const string KEY = 'selling:stock-alerts:carry';

    /** At most this many ids are kept (more wait for the full sweep). */
    private const int MAX = 10_000;

    public static function add(string $workspaceId): void
    {
        try {
            Cache::lock(self::KEY.':lock', 10)->block(5, function () use ($workspaceId): void {
                $ids = self::read();
                $ids[$workspaceId] = true;
                Cache::put(self::KEY, array_slice(array_keys($ids), -self::MAX), now()->addDay());
            });
        } catch (Throwable $e) {
            Log::warning('selling.stock_alerts_cache_unavailable', ['error' => $e::class]); // the full sweep picks it up
        }
    }

    /** @return list<string> the carried ids, removed from the list */
    public static function take(): array
    {
        try {
            return Cache::lock(self::KEY.':lock', 10)->block(5, function (): array {
                $ids = array_keys(self::read());
                Cache::forget(self::KEY);

                return array_values(array_map('strval', $ids));
            });
        } catch (Throwable $e) {
            Log::warning('selling.stock_alerts_cache_unavailable', ['error' => $e::class]);

            return [];
        }
    }

    /** @return array<string, true> */
    private static function read(): array
    {
        $ids = Cache::get(self::KEY);
        $out = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_string($id) && $id !== '') {
                $out[$id] = true;
            }
        }

        return $out;
    }
}
