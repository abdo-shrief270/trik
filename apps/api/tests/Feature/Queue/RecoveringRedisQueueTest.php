<?php

declare(strict_types=1);

use App\Support\Queue\RecoveringRedisQueue;
use App\Support\Queue\WorkerSession;
use App\Support\Sharding\Shards;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\Fixtures\SlowJob;

/*
 * A job whose worker was killed comes back after its own time, about a minute as a rule, and never while its worker lives.
 */
beforeEach(function (): void {
    $this->queue = useRedisQueue();
    $this->redis = Redis::connection('default');
    $this->list = $this->queue.':said';
    $this->said = fn (): array => $this->redis->lrange($this->list, 0, -1);
    $this->workers = collect();
});
afterEach(function (): void {
    foreach ($this->workers as $process) {
        proc_terminate($process, SIGKILL);
        proc_close($process);
    }
    $this->redis->del($this->list, "queues:{$this->queue}", "queues:{$this->queue}:notify", "queues:{$this->queue}:delayed", "queues:{$this->queue}:reserved");
});

/** Seconds until the job that was just taken is due again. */
function rqReserved(): int
{
    return (int) current(test()->redis->zrange('queues:'.test()->queue.':reserved', 0, -1, ['withscores' => true])) - now()->getTimestamp();
}

describe('the time', function (): void {
    it('is the job\'s own, or its worker\'s, and a little more', function (?int $own, int $expected): void {
        $this->freezeSecond(); // a second that ends between taking it and looking would read as one less
        event(new WorkerStarting('redis', $this->queue, new WorkerOptions(timeout: 60)));
        SlowJob::dispatch($this->list, 0, $own);
        $job = queueTake();
        expect(rqReserved())->toBe($expected);
        $job->delete();
        expect((int) $this->redis->zcard("queues:{$this->queue}:reserved"))->toBe(0); // it is found again, as it was written
    })->with(['none of its own' => [null, 65], 'an import' => [3600, 3605], 'no limit: the longest there is' => [0, 3660]]);

    it('is the longest there is where nothing stops a job', function (): void {
        $this->freezeSecond();
        SlowJob::dispatch($this->list, 0); // not in a queue:work
        queueTake();
        expect(rqReserved())->toBe(3660);
    });
});

it('gives a job to somebody else only when its worker is gone, and then first', function (): void {
    // the worker that takes it is another process: its name is locked in a session of its own
    $catalog = app(Shards::class)->catalog();
    config(['database.connections.worker-a' => config("database.connections.{$catalog}")]);
    config(['shards.catalog' => 'worker-a']);
    app(WorkerSession::class)->starts(60);
    SlowJob::dispatch($this->list, 0);
    expect(queueTake())->not->toBeNull();
    config(['shards.catalog' => $catalog]);
    app()->forgetInstance(WorkerSession::class);
    app(WorkerSession::class)->starts(60);

    $this->travel(66)->seconds();
    expect(queueTake())->toBeNull() // late, but there
        ->and(rqReserved())->toBe(10);

    DB::purge('worker-a'); // killed
    $this->travel(11)->seconds();
    SlowJob::dispatch($this->list, 0);
    $back = null;
    for ($until = microtime(true) + 5; $back === null && microtime(true) < $until; usleep(50_000)) {
        $back = queueTake();
        if ($back?->attempts() === 1) { // PostgreSQL hadn't noticed yet
            $back->release();
            $back = null;
            $this->travel(11)->seconds();
        }
    }
    expect($back?->attempts())->toBe(2);
});

it('lets a released job come at its own time, although its worker lives', function (): void {
    app(WorkerSession::class)->starts(60);
    SlowJob::dispatch($this->list, 0);
    queueTake()->release(5);
    expect(queueTake())->toBeNull();
    $this->travel(6)->seconds();
    expect(queueTake()?->attempts())->toBe(2);
});

describe('real workers', function (): void {
    /** `queue:work` with a second for each job, in a process of its own. @return resource */
    function rqWorker(): mixed
    {
        $process = proc_open([PHP_BINARY, 'artisan', 'queue:work', 'redis', '--queue='.test()->queue, '--sleep=0.1', '--timeout=1', '--tries=3', '--max-time=60'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, base_path(), [
            ...getenv(), 'DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'QUEUE_CONNECTION' => 'redis', 'CACHE_STORE' => 'array',
        ]);
        expect($process)->not->toBeFalse();
        test()->workers->push($process);

        return $process;
    }

    /** @param list<string> $lines */
    function rqWaitFor(array $lines, float $seconds): float
    {
        for ($began = microtime(true); (test()->said)() !== $lines && microtime(true) - $began < $seconds; usleep(20_000));

        return microtime(true) - $began;
    }

    it('take over from one that was killed', function (): void {
        $killed = rqWorker();
        SlowJob::dispatch($this->list);
        rqWaitFor(['1 starts'], 15);
        posix_kill(proc_get_status($killed)['pid'], SIGKILL);
        rqWorker();
        expect(rqWaitFor(['1 starts', '2 starts', '2 ends'], 20))->toBeLessThan(12)
            ->and(($this->said)())->toBe(['1 starts', '2 starts', '2 ends']);
    });

    it('never take a job from one that lives, however long it has been silent', function (): void {
        $frozen = rqWorker();
        SlowJob::dispatch($this->list, 1);
        rqWaitFor(['1 starts'], 15);
        $pid = proc_get_status($frozen)['pid'];
        posix_kill($pid, SIGSTOP);
        rqWorker();
        sleep(8); // its time was over after 6
        expect(($this->said)())->toBe(['1 starts']);
        posix_kill($pid, SIGKILL);
        rqWaitFor(['1 starts', '2 starts', '2 ends'], 25);
        expect(($this->said)())->toBe(['1 starts', '2 starts', '2 ends']);
    });
});

it('is the queue everywhere', function (): void {
    expect(Queue::connection('redis'))->toBeInstanceOf(RecoveringRedisQueue::class);
});
