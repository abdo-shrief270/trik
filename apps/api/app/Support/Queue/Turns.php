<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Lines of queued jobs: the jobs of one line run one at a time and in order, on any number of workers, while the rest of
 * the queue runs beside them (one line per customer: "confirm" then "cancel", or two replies).
 *
 *  - **Joining.** A job (InOrder) takes its place when it is pushed, after the commit. Places are compared as text; what
 *    a job queues for its own line while it runs goes right behind it, before the next message's jobs.
 *  - **Waiting costs nothing.** A worker that takes a job out of turn puts its payload aside in the line, as it was, and
 *    goes on with other work. The job ahead brings it back when it is done, at the head of the queue: no polling, no
 *    worker waiting for a lock, no attempt spent.
 *  - **Nobody waits for ever.** A job that is released or fails keeps its place for its next try, but only for the
 *    line's hold; one whose worker was killed for RUNNING_SECONDS (it is back before that: RecoveringRedisQueue). Then the line goes on
 *    without it (WatchTurns, TurnLapsing). It leaves the line when it fails for good.
 *
 * It lives beside the queue, on its Redis connection, and each step is one script, so a payload is always in the queue or
 * in its line. With another queue driver (`sync` in tests) nothing here happens. A job whose place is unknown (queued by
 * the release before, retried by hand, passed over) just runs. Scoped: one per job (Octane, workers).
 */
final class Turns
{
    /** A job counts as running for this long: over the workers' timeout. After that its worker was killed, and the line goes on. */
    private const int RUNNING_SECONDS = 75;

    private const int KEEP_SECONDS = 86400;

    /** ARGV[2]: the place, ARGV[3]: KEEP_SECONDS */
    private const string JOIN = <<<'LUA'
        redis.call('zadd', KEYS[1], 'NX', 0, ARGV[2])
        redis.call('expire', KEYS[1], ARGV[3])
        LUA;

    /** ARGV[2]: the place, ARGV[3]: now */
    private const string LEAVE = <<<'LUA'
        local now = tonumber(ARGV[3])
        idle(ARGV[2])
        if forget(ARGV[2]) and not running(now) then resume(now) end
        return 0
        LUA;

    /** @var array{job: Job, turn: Turn}|null */
    private ?array $current = null;

    public function __construct(private readonly QueueManager $queues, private readonly Dispatcher $events) {}

    /** Called once per process (AppServiceProvider). The services are resolved when a job is queued, never kept. */
    public static function register(QueueManager $queues, Dispatcher $events): void
    {
        $queues->createPayloadUsing(static fn (?string $connection, ?string $queue, array $payload): array => app(self::class)->payload($connection, $payload['data']['command'] ?? null));
        $events->listen(JobQueueing::class, static function (JobQueueing $e): void {
            if (str_contains($e->payload, '"turn":{"lane":')) {
                $turn = self::read($e->payload()['turn'] ?? null);
                if ($turn !== null) {
                    app(self::class)->join($e->connectionName, $turn);
                }
            }
        });
        $events->listen(JobFailed::class, static function (JobFailed $e): void {
            $turns = app(self::class);
            $turn = $turns->of($e->job);
            if ($turn !== null) {
                $turns->leave($e->job, $turn);
            }
        });
    }

    /** The place a job started from the running one takes: right behind it, in the same line. Null outside a line. */
    public function behindCurrent(): ?Turn
    {
        $turn = $this->current['turn'] ?? null;

        return $turn === null ? null : new Turn($turn->lane, $turn->place, $turn->hold);
    }

    /** The running job waits for something that is not its fault (a paused number): its hold starts after that. */
    public function extendHold(int $seconds): void
    {
        if ($this->current !== null) {
            ['job' => $job, 'turn' => $turn] = $this->current;
            $this->run($job->getConnectionName(), $turn->lane, <<<'LUA'
                if lowest() == ARGV[2] then redis.call('hset', KEYS[2], 'head', ARGV[2], 'since', ARGV[3]) end
                return 0
                LUA, [$turn->place, now()->getTimestamp() + $seconds]);
        }
    }

    /**
     * Keeps a place at the end of a line while a batch queues its jobs in whatever order (the webhook drain): they wait
     * behind it, and release() lets them go, in order. Does nothing unless the default queue is Redis.
     *
     * @param  string  $group  who keeps it: when that worker is killed, the next one gives its places up (releaseGroup())
     */
    public function reserve(Turn $turn, string $group): bool
    {
        $connection = (string) config('queue.default');
        if (! self::ordered($connection)) {
            return false;
        }
        $this->run($connection, $turn->lane, self::JOIN."\n".<<<'LUA'
            local kept = prefix .. 'turns-kept:' .. ARGV[4]
            redis.call('hset', kept, ARGV[5], ARGV[2])
            redis.call('expire', kept, ARGV[3])
            return 0
            LUA, [$turn->place, self::KEEP_SECONDS, $group, $turn->lane]);

        return true;
    }

    public function release(Turn $turn, string $group): void
    {
        $this->run((string) config('queue.default'), $turn->lane, "redis.call('hdel', prefix .. 'turns-kept:' .. ARGV[4], ARGV[5])\n".self::LEAVE, [$turn->place, now()->getTimestamp(), $group, $turn->lane]);
    }

    /** The places a killed worker kept: nobody else gives them up, and their lines would wait for the whole hold. */
    public function releaseGroup(string $group): void
    {
        $queue = self::ordered((string) config('queue.default')) ? $this->queues->connection() : null;
        if ($queue instanceof RedisQueue) {
            $kept = $queue->getConnection()->command('hgetall', ['turns-kept:'.$group]);
            foreach (is_array($kept) ? $kept : [] as $lane => $place) {
                $this->release(new Turn((string) $lane, (string) $place), $group);
            }
        }
    }

    public function of(Job $job): ?Turn
    {
        return $job instanceof RedisJob ? self::read($job->payload()['turn'] ?? null) : null;
    }

    /** May the job run now? If not, its payload has been put aside: delete the job. */
    public function enter(Job $job, Turn $turn): bool
    {
        $token = Str::random(12);
        $state = (int) $this->run($job->getConnectionName(), $turn->lane, <<<'LUA'
            if not redis.call('zscore', KEYS[1], ARGV[2]) then return 1 end
            local now, head = tonumber(ARGV[3]), lowest()
            local busy = running(now)
            if head == ARGV[2] and (not busy or busy == head) then
                if redis.call('hget', KEYS[2], 'head') ~= head then redis.call('hset', KEYS[2], 'head', head, 'since', now) end
                redis.call('hset', KEYS[2], 'busy', head, 'busy_until', now + tonumber(ARGV[4]))
                return 1
            end
            redis.call('hset', KEYS[2], 'job:' .. ARGV[2], ARGV[5] .. '\n' .. ARGV[6])
            redis.call('expire', KEYS[2], 86400)
            if redis.call('hget', KEYS[2], 'head') ~= head then redis.call('hset', KEYS[2], 'head', head, 'since', now) end
            if tonumber(redis.call('hget', KEYS[2], 'watched_until') or 0) < now then
                redis.call('hset', KEYS[2], 'watch', ARGV[7], 'watched_until', now + tonumber(ARGV[8]) + 120)
                return 2
            end
            return 0
            LUA, [$turn->place, now()->getTimestamp(), self::RUNNING_SECONDS, $job->getQueue(), $job->getRawBody(), $token, $turn->hold]);
        if ($state === 2) {
            WatchTurns::dispatch($turn->lane, $turn->hold, $token)->onConnection($job->getConnectionName())->onQueue($job->getQueue())->delay(self::look($turn->hold));
        }

        return $state === 1;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function during(Job $job, Turn $turn, Closure $work): mixed
    {
        $before = $this->current;
        $this->current = ['job' => $job, 'turn' => $turn];
        try {
            return $work();
        } finally {
            $this->current = $before;
        }
    }

    /** Not running any more, but still first: its next try is queued. */
    public function pause(Job $job, Turn $turn): void
    {
        $this->run($job->getConnectionName(), $turn->lane, "idle(ARGV[2])\nreturn 0", [$turn->place]);
    }

    /** Done (or failed for good): the next in line comes back to the head of the queue if it was put aside. */
    public function leave(Job $job, Turn $turn): void
    {
        $this->leaveOn($job->getConnectionName(), $turn);
    }

    /**
     * WatchTurns: passes over a first in line that used up its hold and isn't running. Returns when to look again, or
     * null when nobody waits any more (or another watch took over).
     */
    public function watch(string $connection, string $lane, int $hold, string $token): ?int
    {
        [$state, $value] = (array) $this->run($connection, $lane, <<<'LUA'
            if redis.call('hget', KEYS[2], 'watch') ~= ARGV[2] then return {0, ''} end
            local now, hold = tonumber(ARGV[3]), tonumber(ARGV[4])
            if redis.call('zcard', KEYS[1]) < 2 and not redis.call('hget', KEYS[2], 'job:' .. (lowest() or '')) then
                redis.call('hdel', KEYS[2], 'watch', 'watched_until')
                return {0, ''}
            end
            local again = function (seconds)
                seconds = math.min(seconds, tonumber(ARGV[5]))
                redis.call('hset', KEYS[2], 'watched_until', now + seconds + 120)
                return {1, tostring(seconds)}
            end
            if running(now) then return again(math.max(1, tonumber(redis.call('hget', KEYS[2], 'busy_until')) - now + 1)) end
            if resume(now) then return again(hold) end
            local due = tonumber(redis.call('hget', KEYS[2], 'since')) + hold
            local killed = redis.call('hget', KEYS[2], 'busy') == lowest() -- it never said that it stopped
            if due > now and not killed then return again(due - now) end
            redis.call('hset', KEYS[2], 'watched_until', now + hold + 120)
            return {2, lowest()}
            LUA, [$token, now()->getTimestamp(), $hold, self::look($hold)]);
        if ((int) $state === 0) {
            return null;
        }
        if ((int) $state === 1) {
            return max(1, (int) $value);
        }
        $this->events->dispatch(new TurnLapsing($lane, (string) $value));
        $this->run($connection, $lane, <<<'LUA'
            local now = tonumber(ARGV[3])
            if lowest() ~= ARGV[2] or running(now) then return 0 end
            forget(ARGV[2])
            resume(now)
            return 1
            LUA, [(string) $value, now()->getTimestamp()]);

        return self::look($hold);
    }

    /** The watch looks at a line at least this often, so a killed worker's job doesn't keep it for a long hold. */
    private static function look(int $hold): int
    {
        return max(1, min($hold, self::RUNNING_SECONDS + 1));
    }

    private function join(string $connection, Turn $turn): void
    {
        $this->run($connection, $turn->lane, self::JOIN."\nreturn 0", [$turn->place, self::KEEP_SECONDS]);
    }

    private function leaveOn(string $connection, Turn $turn): void
    {
        $this->run($connection, $turn->lane, self::LEAVE, [$turn->place, now()->getTimestamp()]);
    }

    /** @return array{turn?: array{lane: string, place: string, hold: int}} */
    private function payload(?string $connection, mixed $command): array
    {
        $turn = $command instanceof InOrder && self::ordered($connection) ? $command->turn() : null;
        if ($turn === null) {
            return [];
        }
        $place = $turn->exact ? $turn->place : $turn->place.'.'.Str::uuid7();

        return ['turn' => ['lane' => $turn->lane, 'place' => $place, 'hold' => $turn->hold]];
    }

    private static function ordered(?string $connection): bool
    {
        return config('queue.connections.'.($connection ?? config('queue.default')).'.driver') === 'redis';
    }

    private static function read(mixed $turn): ?Turn
    {
        return is_array($turn) && is_string($turn['lane'] ?? null) && is_string($turn['place'] ?? null)
            ? new Turn($turn['lane'], $turn['place'], (int) ($turn['hold'] ?? Turn::HOLD_REACTION), exact: true) : null;
    }

    /**
     * One step, atomic. KEYS: the line (a sorted set, every score 0, so it sorts by the place's text) and its state (a
     * hash: `head` and `since`, `busy` and `busy_until`, the watch, and `job:<place>` = queue, new line, payload).
     *
     * @param  list<int|string>  $args  ARGV[2] and on
     */
    private function run(string $connection, string $lane, string $script, array $args): mixed
    {
        $queue = $this->queues->connection($connection);
        if (! $queue instanceof RedisQueue) {
            return 0;
        }
        $key = 'turns:'.$lane;

        $result = $queue->getConnection()->command('eval', [<<<'LUA'
            local prefix = string.sub(KEYS[1], 1, #KEYS[1] - #ARGV[1])
            local function lowest() return redis.call('zrange', KEYS[1], 0, 0)[1] end
            local function running(now)
                local busy = redis.call('hget', KEYS[2], 'busy')
                if busy and tonumber(redis.call('hget', KEYS[2], 'busy_until') or 0) > now then return busy end
                return false
            end
            local function idle(place)
                if redis.call('hget', KEYS[2], 'busy') == place then redis.call('hdel', KEYS[2], 'busy', 'busy_until') end
            end
            local function forget(place)
                redis.call('hdel', KEYS[2], 'job:' .. place)
                return redis.call('zrem', KEYS[1], place) == 1
            end
            local function resume(now)
                local head = lowest()
                if not head then redis.call('del', KEYS[2]) return false end
                if redis.call('hget', KEYS[2], 'head') ~= head then redis.call('hset', KEYS[2], 'head', head, 'since', now) end
                local job = redis.call('hget', KEYS[2], 'job:' .. head)
                if not job then return false end
                local cut = string.find(job, '\n', 1, true)
                local queue = prefix .. 'queues:' .. string.sub(job, 1, cut - 1)
                redis.call('hdel', KEYS[2], 'job:' .. head)
                redis.call('lpush', queue, string.sub(job, cut + 1))
                redis.call('rpush', queue .. ':notify', 1)
                redis.call('expire', KEYS[2], 86400)
                return true
            end
            LUA."\n".$script, [$key, $key.':state', $key, ...$args], 2]);
        if ($result === false || $result === null) {
            throw new RuntimeException('A line of jobs could not be read or changed in Redis.'); // never taken for an answer: the payload would be lost
        }

        return $result;
    }
}
