<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\RedisQueue;
use RuntimeException;

/**
 * Jobs that take minutes (a store's first import, an export, a search for duplicates) wait in a queue of their own, `long`, and never
 * take every worker: at most half of the workers have one at a time, and at least one of them. Two of them at once held up every message,
 * order and live update on the server, for as long as they ran.
 *
 * Nothing on the server has to know: the workers' command stays `--queue=default` (as for CampaignQueue, which asks here). A worker
 * takes one when nothing is due on its own queues, and every PASSED_OVER_SECONDS all the same, so that they run where there is always
 * something else. How many workers there are is counted from those that asked in the last ASKED_SECONDS and those that have a long job.
 * Only processes that still live count (WorkerSession): workers that started again would be there twice for a minute, enough for both to
 * take one, and a killed one's job, which comes back after its own time, would keep the queue shut for up to an hour.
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

    /** Until a worker asks again whether it may have one, when the others have as many as they may. */
    private const float FULL_SECONDS = 1.0;

    /** An idle worker looks again after this: nobody waits a second for a worker that has nothing to do. */
    private const float IDLE_SECONDS = 0.2;

    /** When this worker last asked (hrtime, seconds). */
    private ?float $asked = null;

    /** Not again before this (hrtime, seconds). */
    private float $full = 0.0;

    public function __construct(private readonly QueueManager $queues, private readonly WorkerSession $session) {}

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
        $this->asked = $now = hrtime(true) / 1e9;
        $me = $now >= $this->full ? $this->session->name() : null; // null: the database is away, which such a job needs
        if ($me === null || ($there = $this->turn($me)) === null) {
            return null;
        }
        try {
            $running = array_filter($there['running'], fn (string $worker): bool => $worker === '' || $this->session->lives($worker));
            $others = array_filter(array_diff($there['asked'], $running, [$me]), $this->session->lives(...));
            if (count($running) >= max(1, intdiv(count($running) + count($others) + 1, 2))) {
                $this->full = $now + self::FULL_SECONDS;

                return null;
            }

            return $pop(self::NAME);
        } finally { // the job in hand comes first: a turn that isn't given back ends by itself
            rescue(fn (): mixed => $this->run("if redis.call('get', KEYS[2]) == ARGV[1] then redis.call('del', KEYS[2]) end\nreturn 1", [$me]), report: false);
        }
    }

    /**
     * This worker's turn to decide, when something waits and nobody else is deciding.
     *
     * @return array{asked: list<string>, running: list<string>}|null the workers that asked lately, and those that have one ('': it didn't say who)
     */
    private function turn(string $me): ?array
    {
        $there = $this->run(<<<'LUA'
            local now = tonumber(ARGV[2])
            redis.call('zadd', KEYS[1], now, ARGV[1])
            redis.call('zremrangebyscore', KEYS[1], '-inf', now - tonumber(ARGV[3]))
            redis.call('expire', KEYS[1], ARGV[3])
            local queue = string.sub(KEYS[1], 1, #KEYS[1] - #ARGV[5]) .. 'queues:' .. ARGV[6]
            if redis.call('llen', queue) + redis.call('zcount', queue .. ':delayed', '-inf', now) + redis.call('zcount', queue .. ':reserved', '-inf', now) == 0 then return {} end
            if not redis.call('set', KEYS[2], ARGV[1], 'NX', 'EX', ARGV[4]) then return {} end
            local running = {}
            for i, job in ipairs(redis.call('zrangebyscore', queue .. ':reserved', '(' .. now, '+inf')) do
                local worker = cjson.decode(job)['worker']
                running[i] = type(worker) == 'string' and worker or ''
            end
            return {redis.call('zrange', KEYS[1], 0, -1), running}
            LUA, [$me, now()->getTimestamp(), self::ASKED_SECONDS, self::TURN_SECONDS, self::WORKERS, self::NAME]);
        if (! is_array($there) || count($there) !== 2) {
            return null;
        }
        [$asked, $running] = array_map(fn (mixed $names): array => array_map(strval(...), array_values((array) $names)), $there);

        return ['asked' => $asked, 'running' => $running];
    }

    /** @param list<int|string> $args */
    private function run(string $script, array $args): mixed
    {
        $queue = $this->queues->connection();
        if (! $queue instanceof RedisQueue) {
            return [];
        }
        $answer = $queue->getConnection()->command('eval', [$script, [self::WORKERS, self::WORKERS.':long', ...$args], 2]);
        if ($answer === false || $answer === null) { // said aloud: these jobs would wait for ever
            throw new RuntimeException('The queue of long jobs could not be read in Redis.');
        }

        return $answer;
    }
}
