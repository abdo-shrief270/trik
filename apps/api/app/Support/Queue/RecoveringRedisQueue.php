<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Queue\RedisQueue;

/**
 * The Redis queue, with one difference: when a job whose worker was killed comes back.
 *
 * A worker that takes a job says until when nobody else may have it. Laravel has one time for all jobs (`retry_after`), which
 * must be longer than the longest one, an import of an hour: so a "confirm" whose worker was killed came back after an hour,
 * too. Here it is the job's own: the time after which its worker stops it (its `$timeout`, or the worker's `--timeout`) and
 * SPARE_SECONDS. When that is over, somebody else gets it only if the worker is really gone (WorkerSession): a
 * worker stops a job between two steps of PHP, and one that is stuck in a single call, or frozen, is late.
 *
 * So a job never runs beside itself, unless its worker lost its database connection *and* overran its time.
 * `retry_after` still holds for what no `queue:work` took, or a worker without a time limit. The release before reads the same
 * queues and knows only the time, which is long enough without the question.
 */
final class RecoveringRedisQueue extends RedisQueue
{
    /** A worker that reached a job's time needs a moment to fail the job and end. Less than Turns gives a killed one (75 s). */
    public const int SPARE_SECONDS = 5;

    /** Until the next look at a job whose worker is late. */
    private const int LATE_SECONDS = 10;

    private const string POP = <<<'LUA'
        local job, reserved = redis.call('lpop', KEYS[1]), false
        if job ~= false then
            reserved = cjson.decode(job)
            reserved['attempts'] = reserved['attempts'] + 1
            reserved['worker'] = ARGV[4] ~= '' and ARGV[4] or nil
            local at, limit = tonumber(ARGV[1]), tonumber(ARGV[3])
            if limit > 0 and type(reserved['timeout']) == 'number' then limit = reserved['timeout'] end
            if limit > 0 then at = tonumber(ARGV[2]) + limit end
            reserved = cjson.encode(reserved)
            redis.call('zadd', KEYS[2], at, reserved)
            redis.call('lpop', KEYS[3])
        end
        return {job, reserved}
        LUA;

    /**
     * @param  string  $queue
     */
    protected function migrate($queue): void
    {
        $this->migrateExpiredJobs($queue.':delayed', $queue);

        $expired = $this->getConnection()->command('zrangebyscore', [$queue.':reserved', '-inf', (string) $this->currentTime(), ['limit' => [0, 20]]]);
        foreach (is_array($expired) ? $expired : [] as $payload) {
            $worker = json_decode((string) $payload, true)['worker'] ?? null;
            if (is_string($worker) && app(WorkerSession::class)->lives($worker)) {
                $this->getConnection()->command('eval', ["redis.call('zadd', KEYS[1], 'XX', ARGV[1], ARGV[2])\nreturn 1",
                    [$queue.':reserved', $this->availableAt(self::LATE_SECONDS), $payload], 1]);

                continue;
            }
            // to the head: it has waited long enough. Once, however many workers look
            $this->getConnection()->command('eval', [<<<'LUA'
                if redis.call('zrem', KEYS[1], ARGV[1]) == 1 then
                    redis.call('lpush', KEYS[2], ARGV[1])
                    redis.call('rpush', KEYS[3], 1)
                end
                return 1
                LUA, [$queue.':reserved', $queue, $queue.':notify', $payload], 3]);
        }
    }

    /**
     * @param  string  $queue
     * @param  bool  $block
     * @return array{0: string|false|null, 1: string|false|null}
     */
    protected function retrieveNextJob($queue, $block = true): array
    {
        $worker = app(WorkerSession::class);
        $limit = $worker->timeout();
        $next = $this->getConnection()->command('eval', [self::POP, [$queue, $queue.':reserved', $queue.':notify',
            $this->availableAt((int) $this->retryAfter), $this->availableAt(self::SPARE_SECONDS), $limit ?? 0, $limit === null ? '' : (string) $worker->name()], 3]);
        if (! is_array($next)) {
            return [null, null];
        }
        [$job, $reserved] = $next;
        if (! $job && $this->blockFor !== null && $block && $this->getConnection()->command('blpop', [[$queue.':notify'], $this->blockFor])) {
            return $this->retrieveNextJob($queue, false);
        }

        return [$job, $reserved];
    }
}
