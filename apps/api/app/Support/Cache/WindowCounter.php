<?php

declare(strict_types=1);

namespace App\Support\Cache;

use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Repository;

/**
 * A counter for a fixed time window that always expires. `add($key, 0, $ttl)` then `increment()` is two commands: when
 * the key expires between them (the window's edge), INCRBY creates it again WITHOUT a TTL and the counter (and the budget
 * it measures) never resets. On Redis this is one Lua script: INCRBY, then EXPIRE when the key has no TTL, atomically.
 * Other stores (the array store in tests, the database) keep add + increment.
 */
final class WindowCounter
{
    private const string SCRIPT = <<<'LUA'
        local value = redis.call('INCRBY', KEYS[1], ARGV[1])
        if redis.call('TTL', KEYS[1]) < 0 then
            redis.call('EXPIRE', KEYS[1], ARGV[2])
        end
        return value
        LUA;

    /** Adds $by (negative to give back) and returns the new value; the key expires $ttl seconds after it was created. */
    public static function add(Repository $store, string $key, int $by, int $ttl): int
    {
        $ttl = max(1, $ttl);
        $backend = $store->getStore();
        if ($backend instanceof RedisStore) {
            // the store's prefix, as RedisStore::increment() adds it; the connection's own prefix is added by the client
            return (int) $backend->connection()->eval(self::SCRIPT, 1, $backend->getPrefix().$key, $by, $ttl);
        }

        $store->add($key, 0, $ttl);
        $value = $by >= 0 ? $store->increment($key, $by) : $store->decrement($key, -$by);

        return is_numeric($value) ? (int) $value : 0;
    }
}
