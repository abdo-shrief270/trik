<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * For a unique job (`ShouldBeUnique`, `ShouldBeUniqueUntilProcessing`): its lock is taken only when the job really goes
 * to a queue. On the `sync` driver the job runs at once, and on the `null` driver (`trik:demo`, nothing runs) it never
 * runs at all, so a lock there only blocks the next real run of the same key for `uniqueFor` seconds (a fresh demo could
 * not recompute its profit days for 15 minutes). In those two modes the lock goes to a throwaway in-memory store: taking
 * and releasing it touch nothing shared, so no lock is taken and none is released.
 */
trait UniqueWhenQueued
{
    public function uniqueVia(): Cache
    {
        return self::queueRunsInline($this->connection ?? null) ? new Repository(new ArrayStore) : app(Cache::class);
    }

    /** True when the connection's driver is `sync` or `null`: nothing waits in a queue. */
    public static function queueRunsInline(?string $connection): bool
    {
        $connection ??= config('queue.default');
        $driver = is_string($connection) ? config("queue.connections.{$connection}.driver") : null;

        return in_array($driver, ['sync', 'null'], true);
    }
}
