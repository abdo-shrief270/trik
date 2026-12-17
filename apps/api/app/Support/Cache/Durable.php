<?php

declare(strict_types=1);

namespace App\Support\Cache;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * The cache store for state that must not be evicted or flushed with the cache (#361): idempotency responses,
 * sign-in challenges, install states, staff session marks, stop signals. In production it is `redis-durable`, on the
 * queue instance (noeviction); elsewhere it is the default store. The rate limiter uses it too (`cache.limiter`), and
 * locks taken on any Redis store are on the queue instance already (`lock_connection`).
 *
 * Keep what goes here small and short-lived: a full queue instance stops the queues.
 */
final class Durable
{
    public static function store(): Repository
    {
        $name = config('cache.durable');

        return Cache::store(is_string($name) && $name !== '' ? $name : null);
    }

    /**
     * Reads and removes $key, for single-use state (install states, consent links, pending installs). Only the caller
     * whose delete removed the key gets the value: two requests racing for the same state can't both use it (Redis
     * DEL answers how many keys it removed; Repository::pull() is a get then a forget, so both racers would win).
     */
    public static function take(string $key): mixed
    {
        $store = self::store();
        $value = $store->get($key);

        return $value !== null && $store->forget($key) ? $value : null;
    }
}
