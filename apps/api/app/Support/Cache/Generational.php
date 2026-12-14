<?php

declare(strict_types=1);

namespace App\Support\Cache;

use App\Support\Sharding\Catalog;
use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Cached state that a change must reach every reader at once: a workspace's suspension, its features, its limits,
 * maintenance mode. A value is cached in the shared cache (Redis, the default store: evictable) under a **generation**:
 * `{name}:{id}:{gen}`, where `{name}:gen:{id}` is a counter that every change increments, in the write's transaction and
 * again once it commits (or rolls back). A reader reads the generation first, so a read that loaded the catalog before a
 * change committed can only refill an entry under a generation nobody reads any more. Plain forget-on-change can't
 * promise that: a slow reader puts the old value back after the forget, and it is served until the entry expires.
 *
 * - The generation key lives 24 h; when it is missing (expired, evicted, first read) it restarts at random, so entries
 *   left under an earlier run of generations are never read back.
 * - Cache down on read: reported, then the value is loaded directly (never a default: a suspended workspace must not be
 *   treated as active while Redis is out) and nothing is cached. A cache that can be read but not written: reported,
 *   the loaded value is returned.
 * - Cache down on a change: the in-transaction bump throws, so the change rolls back (better a 5xx than a value the
 *   cache contradicts). The after-commit and after-rollback bumps are reported, not thrown: the change has happened.
 * - A loaded value must never be null (null means "not cached").
 *
 * Static and stateless (Octane). Not the Durable store: a counter per workspace must stay evictable.
 */
final class Generational
{
    /** Longer than any entry's TTL; when it expires (or is evicted) the generation restarts at random. */
    public const int GENERATION_TTL = 86400;

    /**
     * The cached value, or $load() cached for $ttl seconds under the current generation.
     *
     * @template T
     *
     * @param  Closure(): T  $load
     * @return T
     */
    public static function remember(string $name, string $id, int $ttl, Closure $load): mixed
    {
        try {
            // the generation first: what is loaded below is at least as new as this generation
            $key = self::dataKey($name, $id, self::generation($name, $id));
            $cached = Cache::get($key);
        } catch (Throwable $e) {
            report($e);

            return $load();
        }
        if ($cached !== null) {
            /** @var T $cached */
            return $cached;
        }

        $fresh = $load();
        try {
            Cache::put($key, $fresh, $ttl);
        } catch (Throwable $e) {
            report($e);
        }

        return $fresh;
    }

    /**
     * Call in the write's transaction (on the catalog): a new generation now (a cache failure throws, so the change rolls
     * back), and again after it commits (a read that started between the two must not be cached where readers look
     * next) or rolls back (a read inside the transaction may have cached a value that never happened).
     * Outside a transaction the second bump runs at once.
     */
    public static function invalidate(string $name, string $id): void
    {
        self::bump($name, $id);
        $again = static function () use ($name, $id): void {
            try {
                self::bump($name, $id);
            } catch (Throwable $e) {
                report($e);
            }
        };

        // attach to the last pending transaction ON THE CATALOG: the manager's own addCallback would use the last one on
        // any connection, so inside a shard transaction nested in a catalog one the "after commit" bump would fire early
        $catalog = Catalog::connection()->getName();
        $transaction = app('db.transactions')->callbackApplicableTransactions()
            ->last(static fn ($t): bool => $t->connection === $catalog);
        if ($transaction === null) {
            $again();

            return;
        }
        $transaction->addCallback($again);
        $transaction->addCallbackForRollback($again);
    }

    /** A new generation: every entry cached so far for this id is never read again. Throws when the cache is down. */
    public static function bump(string $name, string $id): void
    {
        $key = self::generationKey($name, $id);
        Cache::add($key, self::randomStart(), self::GENERATION_TTL);
        if (Cache::increment($key) === 1) {
            // the key was evicted between add and increment: INCR recreated it at 1 with no TTL
            Cache::put($key, self::randomStart(), self::GENERATION_TTL);
        }
    }

    /** The current generation; a missing one restarts at random (atomic: a concurrent reader or writer that got there first wins). */
    public static function generation(string $name, string $id): int
    {
        $key = self::generationKey($name, $id);
        $generation = Cache::get($key);
        if ($generation === null) {
            $start = self::randomStart();
            $generation = Cache::add($key, $start, self::GENERATION_TTL) ? $start : Cache::get($key);
        }

        return (int) $generation;
    }

    public static function dataKey(string $name, string $id, int $generation): string
    {
        return "{$name}:{$id}:{$generation}";
    }

    public static function generationKey(string $name, string $id): string
    {
        return "{$name}:gen:{$id}";
    }

    private static function randomStart(): int
    {
        return random_int(1, 2 ** 52);
    }
}
