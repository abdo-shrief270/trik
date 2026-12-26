<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Sharding\Shards;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Support\Str;
use PDO;
use Throwable;

/**
 * Tells whether the worker that took a job still lives (RecoveringRedisQueue): each queue worker holds an advisory lock in
 * its session on the catalog, under a name that goes with the jobs it takes. The session ends with the process, so whoever
 * can take that lock knows that the worker is gone, or at least its connection. A singleton: it belongs to the process.
 */
final class WorkerSession
{
    /** How long this worker lets a job run that says nothing itself (`--timeout`); null outside a worker, or when it has no limit. */
    private ?int $timeout = null;

    private ?string $name = null;

    private ?PDO $session = null;

    public function __construct(private readonly DatabaseManager $db, private readonly Shards $shards) {}

    /** Called once per process (AppServiceProvider). */
    public static function register(Dispatcher $events): void
    {
        $events->listen(WorkerStarting::class, static fn (WorkerStarting $e) => app(self::class)->starts((int) $e->workerOptions->timeout));
    }

    public function starts(int $timeout): void
    {
        // without pcntl nothing stops a job at its time
        $this->timeout = $timeout > 0 && extension_loaded('pcntl') ? $timeout : null;
    }

    public function timeout(): ?int
    {
        return $this->timeout;
    }

    /** This worker's name, locked in its session; null while the database is away. A new session gets a new one. */
    public function name(): ?string
    {
        $db = $this->connection();
        if ($this->session !== null && $db->getRawPdo() === $this->session) {
            return $this->name;
        }
        try {
            $name = Str::random(20);
            $this->name = $db->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [self::key($name)]) ? $name : null;
            $this->session = $this->name === null ? null : $db->getPdo();
        } catch (Throwable) {
            $this->name = $this->session = null; // the job says so itself when it needs the database
        }

        return $this->name;
    }

    /** Is the worker of this name still there? True also when nobody can say. */
    public function lives(string $name): bool
    {
        if ($name === $this->name) {
            return false; // it asks, so it isn't working on that job
        }
        try {
            $db = $this->connection();
            $free = (bool) $db->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [self::key($name)]);
            if ($free) {
                $db->scalar('select pg_advisory_unlock(hashtextextended(?, 0))', [self::key($name)]);
            }

            return ! $free;
        } catch (Throwable) {
            return true;
        }
    }

    private static function key(string $name): string
    {
        return 'queue-worker:'.$name;
    }

    private function connection(): Connection
    {
        return $this->db->connection($this->shards->catalog());
    }
}
