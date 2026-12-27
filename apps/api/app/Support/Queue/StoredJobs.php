<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Jobs that belong to a change and must not get lost between its commit and the queue: a message that is stored and has to be sent,
 * what a customer's message sets off. They are written in the change's own transaction (`queue_stored_jobs`, on the workspace's
 * shard), queued right after the commit, and the row is deleted. When the process is killed in between, or Redis is away, the row stays:
 *
 *  - the next job of the same line (Turns: a customer's messages) takes it along, in its place;
 *  - otherwise `queue:resume-stored` queues it within a minute.
 *
 * However many find a row, its jobs are queued once (RecoveringRedisQueue::pushTogether remembers its id for ten minutes). After that, with
 * a push whose row could not be deleted for so long, a job can come a second time: it looks at the state it finds, as any job does that comes back after a kill.
 *
 * With another queue than Redis (`sync` in tests) jobs are queued after the commit, as always. The jobs must not be unique (BatchJobs).
 * WhatsApp's batches have the same with a table of their own, taken under the number's lock (WhatsApp\Application\Reactions).
 *
 * @phpstan-type Job array{queue: string, payload: string, at: int}
 */
final class StoredJobs
{
    /** What is younger is still in the hands of its own process, which needs milliseconds. */
    public const int LEFT_SECONDS = 10;

    private const int ROWS = 500;

    public function __construct(private readonly BatchJobs $batch, private readonly QueueManager $queues, private readonly TenantContext $tenant) {}

    /** Instead of `dispatch($job)->afterCommit()`. Inside the workspace, and in the transaction that stores what the job is about. */
    public function dispatch(object $job): void
    {
        if ($this->batch->recording()) { // part of a batch that is kept as a whole
            dispatch($job);

            return;
        }
        if (! $this->batch->available()) {
            dispatch($job)->afterCommit();

            return;
        }
        $this->with(static function () use ($job): void {
            dispatch($job);
        }, $job instanceof InOrder ? $job->turn()?->lane : null);
    }

    /**
     * Runs $change and keeps every job it queues, and what it sets off (BatchJobs::afterwards()). In the change's transaction.
     *
     * @param  Closure(): void  $change
     */
    public function with(Closure $change, ?string $line = null): void
    {
        if (! $this->batch->available() || $this->batch->recording()) {
            $change();

            return;
        }
        $jobs = $this->batch->record($change);
        if ($jobs !== []) {
            [$workspace, $id] = [$this->tenant->require(), (string) Str::uuid7()];
            // `behind`: a killed process left something of this line, which comes first
            $behind = (bool) DB::selectOne('insert into queue_stored_jobs (workspace_id, id, line, jobs) values (?, ?, ?, ?)'
                .' returning exists (select 1 from queue_stored_jobs b where b.workspace_id = ? and b.line = ?) as behind',
                [$workspace, $id, $line, json_encode($jobs, JSON_THROW_ON_ERROR), $workspace, $line])?->behind;
            DB::afterCommit(function () use ($workspace, $id, $jobs, $line, $behind): void {
                try {
                    $this->inWorkspace($workspace, fn () => $behind ? $this->queueLeft($line) : $this->queue($workspace, $id, $jobs));
                } catch (Throwable $e) {
                    report($e); // stored all the same: queue:resume-stored has it within a minute
                }
            });
        }
    }

    /**
     * Queues what killed processes left in this workspace, in the order it was stored: all of one line, or what is older than LEFT_SECONDS (ROWS
     * at most: call it until it finds nothing).
     *
     * A line waits for whoever has its rows in hand: they are not queued yet, and passing over them would send the later message first. When that
     * takes too long, this row stays behind them for `queue:resume-stored`.
     *
     * @return int the rows
     */
    public function queueLeft(?string $line = null): int
    {
        return DB::transaction(function () use ($line): int {
            $workspace = $this->tenant->require();
            if ($line !== null) {
                DB::statement("set local lock_timeout = '5s'");
            }
            $rows = DB::table('queue_stored_jobs')->where('workspace_id', $workspace)
                ->when($line !== null, fn ($q) => $q->where('line', $line), fn ($q) => $q->whereRaw('created_at < now() - make_interval(secs => ?)', [self::LEFT_SECONDS]))
                ->orderBy('id')->limit(self::ROWS)->lock($line === null ? 'for update skip locked' : 'for update')->get(['id', 'jobs']);
            foreach ($rows as $row) {
                $this->queue($workspace, (string) $row->id, json_decode((string) $row->jobs, true, flags: JSON_THROW_ON_ERROR));
            }

            return $rows->count();
        });
    }

    /** @param list<Job> $jobs */
    private function queue(string $workspace, string $id, array $jobs): void
    {
        $queue = $this->queues->connection();
        assert($queue instanceof RecoveringRedisQueue);
        $queue->pushTogether($id, $jobs);
        DB::table('queue_stored_jobs')->where('workspace_id', $workspace)->where('id', $id)->delete();
    }

    /** @param Closure(): mixed $do */
    private function inWorkspace(string $workspace, Closure $do): void
    {
        $this->tenant->id() === $workspace ? $do() : $this->tenant->run($workspace, $do);
    }
}
