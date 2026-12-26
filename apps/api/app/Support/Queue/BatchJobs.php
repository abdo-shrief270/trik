<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Events\EventPublisher;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Jobs that must not get lost between a commit and the queue: what is queued while record() runs isn't pushed but
 * written down (RecoveringRedisQueue::enqueueUsing). The caller keeps it in the transaction's database and pushes it
 * after the commit, all at once and only once (RecoveringRedisQueue::pushTogether); whoever finds it left behind does the same.
 *
 * **What else the work sets off** (afterwards()) runs at its end, still inside the transaction, so that its jobs are written down with it: an event
 * that others listen to, or a closure. A listener that throws is reported and loses its own changes and jobs, not
 * the others' (a savepoint). Outside record() afterwards() is `DB::afterCommit()`.
 *
 * **A job that is only queued from here must not be unique** (ShouldBeUnique): its lock is taken at once, in Redis. A worker that is killed before the
 * commit leaves it behind, and the work done again would queue nothing. Unique is fine where something else queues it again (DeliverWebhooks: its sweep).
 *
 * Only with the Redis queue (available()): with `sync` a job runs where it is dispatched. A singleton: record() ends what it began.
 */
final class BatchJobs
{
    /** @var list<array{queue: string, payload: string, at: int}>|null null: not recording */
    private ?array $jobs = null;

    /** @var list<object> */
    private array $steps = [];

    public function __construct(private readonly QueueManager $queues, private readonly Dispatcher $events) {}

    public function available(): bool
    {
        return $this->queues->connection() instanceof RecoveringRedisQueue;
    }

    public function recording(): bool
    {
        return $this->jobs !== null;
    }

    /** @param int $at when it is due (0: at once) */
    public function add(string $queue, string $payload, int $at): void
    {
        $this->jobs[] = ['queue' => $queue, 'payload' => $payload, 'at' => $at];
    }

    /** Set off by the work, and done after it. @param object $step an event, or a closure */
    public function afterwards(object $step): void
    {
        if ($this->recording()) {
            $this->steps[] = $step;

            return;
        }
        DB::afterCommit(fn () => $this->take($step));
    }

    /**
     * Must run inside the transaction that keeps the jobs.
     *
     * @param  Closure(): void  $work
     * @return list<array{queue: string, payload: string, at: int}>
     */
    public function record(Closure $work): array
    {
        if ($this->recording()) {
            throw new LogicException('One batch at a time.');
        }
        $this->jobs = [];
        try {
            $work();
            $this->takeSteps();

            return $this->jobs ?? [];
        } finally {
            $this->jobs = null;
            $this->steps = [];
        }
    }

    private function takeSteps(): void
    {
        [$jobs, $steps] = [$this->jobs ?? [], $this->steps];
        if ($steps === []) {
            return;
        }
        $level = DB::transactionLevel();
        try {
            DB::transaction(function (): void {
                for ($i = 0; isset($this->steps[$i]); $i++) { // a step may add others
                    $this->take($this->steps[$i]);
                }
                self::stillGood();
            });
        } catch (Throwable $e) {
            self::stillIn($level, $e);
            // which one was it? Once more, each listener by itself
            [$this->jobs, $this->steps] = [$jobs, $steps];
            for ($i = 0; isset($this->steps[$i]); $i++) {
                foreach ($this->parts($this->steps[$i]) as $part) {
                    [$jobs, $steps] = [$this->jobs, $this->steps];
                    try {
                        DB::transaction(function () use ($part): void {
                            $part();
                            self::stillGood();
                        });
                    } catch (Throwable $e) {
                        [$this->jobs, $this->steps] = [$jobs, $steps];
                        self::stillIn($level, $e);
                        report($e);
                    }
                }
            }
        }
    }

    /** A listener may have caught an error of PostgreSQL itself: the transaction takes nothing more, and only a rollback to its savepoint helps. */
    private static function stillGood(): void
    {
        DB::unprepared('select 1');
    }

    /**
     * When the connection is lost inside a savepoint, Laravel forgets the whole transaction, and the next statement would run
     * on a new connection, outside any: the batch is gone, and must fail.
     */
    private static function stillIn(int $level, Throwable $e): void
    {
        if (DB::transactionLevel() !== $level) {
            throw $e;
        }
    }

    private function take(object $step): void
    {
        $step instanceof Closure ? $step() : app(EventPublisher::class)->publish($step);
    }

    /** @return list<Closure(): mixed> */
    private function parts(object $step): array
    {
        return $step instanceof Closure ? [static fn (): mixed => $step()]
            : array_map(static fn (callable $listener): Closure => static fn (): mixed => $listener($step::class, [$step]), array_values($this->events->getListeners($step::class)));
    }
}
