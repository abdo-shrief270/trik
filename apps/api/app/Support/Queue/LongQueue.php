<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Str;

/**
 * Jobs that take minutes (a store's first import, an export, a search for duplicates) wait in a queue of their own, `long`, and never
 * take every worker: at most half of the workers have one at a time, and at least one of them. Two of them at once held up every message,
 * order and live update on the server, for as long as they ran.
 *
 * Nothing on the server has to know: the workers' command stays `--queue=default` (as for CampaignQueue, which asks here). A worker
 * takes one when nothing is due on its own queues, and every PASSED_OVER_SECONDS all the same, so that they run where there is always
 * something else. How many workers there are is counted from those that asked in the last ASKED_SECONDS.
 *
 * With another driver than Redis the jobs stay where they were. A singleton: what it remembers belongs to the worker process.
 */
final class LongQueue
{
    public const string NAME = 'long';

    private const string WORKERS = 'queue-workers';

    private const float PASSED_OVER_SECONDS = 10.0;

    /** Longer than an ordinary job may take (`--timeout`, a minute). */
    private const int ASKED_SECONDS = 70;

    /** Between "it is your turn" and the job in hand. */
    private const int TURN_SECONDS = 5;

    /** An idle worker looks again after this: nobody waits a second for a worker that has nothing to do. */
    private const float IDLE_SECONDS = 0.2;

    private ?string $worker = null;

    /** When this worker last asked (hrtime, seconds). */
    private ?float $asked = null;

    public function __construct(private readonly QueueManager $queues) {}

    /** Called once per process (AppServiceProvider). */
    public static function register(Dispatcher $events): void
    {
        $events->listen(WorkerStarting::class, static function (WorkerStarting $e): void {
            if (config("queue.connections.{$e->connectionName}.driver") === 'redis') {
                data_set($e->workerOptions, 'sleep', min($e->workerOptions->sleep, self::IDLE_SECONDS)); // documented as whole seconds; the worker sleeps parts of one, too
            }
        });
    }

    /** The queue of a job that takes minutes; $otherwise where there are no such queues. */
    public static function name(string $otherwise = 'default'): string
    {
        return config('queue.connections.'.config('queue.default').'.driver') === 'redis' ? self::NAME : $otherwise;
    }

    /** One that has been passed over for a while, before anything else. @param Closure(string, int=): ?Job $pop */
    public function overdue(Closure $pop): ?Job
    {
        $this->asked ??= hrtime(true) / 1e9;

        return hrtime(true) / 1e9 - $this->asked >= self::PASSED_OVER_SECONDS ? $this->take($pop) : null;
    }

    /** One, if this worker may have it. @param Closure(string, int=): ?Job $pop */
    public function take(Closure $pop): ?Job
    {
        $this->asked = hrtime(true) / 1e9;
        $this->worker ??= Str::random(12);
        if (! $this->mayTake()) {
            return null;
        }
        $job = $pop(self::NAME);
        $this->run("if redis.call('get', KEYS[2]) == ARGV[1] then redis.call('del', KEYS[2]) end\nif ARGV[2] == '1' then redis.call('zrem', KEYS[1], ARGV[1]) end\nreturn 1", [$job === null ? 0 : 1]);

        return $job;
    }

    private function mayTake(): bool
    {
        return $this->run(<<<'LUA'
            local now = tonumber(ARGV[2])
            redis.call('zadd', KEYS[1], now, ARGV[1])
            redis.call('zremrangebyscore', KEYS[1], '-inf', now - tonumber(ARGV[3]))
            redis.call('expire', KEYS[1], ARGV[3])
            local queue = string.sub(KEYS[1], 1, #KEYS[1] - #ARGV[5]) .. 'queues:' .. ARGV[6]
            local running = redis.call('zcount', queue .. ':reserved', '(' .. now, '+inf')
            local waits = redis.call('llen', queue) + redis.call('zcount', queue .. ':delayed', '-inf', now) + redis.call('zcount', queue .. ':reserved', '-inf', now)
            if waits == 0 then return 0 end
            local workers = redis.call('zcard', KEYS[1]) + running -- one that has a long job takes itself off the list
            if running >= math.max(1, math.floor(workers / 2)) then return 0 end
            return redis.call('set', KEYS[2], ARGV[1], 'NX', 'EX', ARGV[4]) and 1 or 0
            LUA, [now()->getTimestamp(), self::ASKED_SECONDS, self::TURN_SECONDS, self::WORKERS, self::NAME]) === 1;
    }

    /** @param list<int|string> $args ARGV[2] and on; ARGV[1] is this worker */
    private function run(string $script, array $args): mixed
    {
        $queue = $this->queues->connection();
        if (! $queue instanceof RedisQueue) {
            return 0;
        }

        return $queue->getConnection()->command('eval', [$script, [self::WORKERS, self::WORKERS.':long', (string) $this->worker, ...$args], 2]);
    }
}
