<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Events\EventPublisher;
use App\Support\Queue\BatchJobs;
use App\Support\Queue\RecoveringRedisQueue;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * What a batch of deliveries sets off (a "confirm" to handle, an automation, the welcome message…): its jobs are written in the
 * batch's own transaction and queued right after the commit. A worker that is killed in between leaves them in
 * `whatsapp_reactions`, and the number's next worker queues them before it takes the next message. So a message that is in
 * the inbox always sets off its work, in order; a job is queued once.
 *
 * With another queue than Redis (`sync`) the events are published after the commit, as a job runs where it is dispatched.
 */
final class Reactions
{
    /** What a batch without a number (statuses) left is taken after this: its own worker needs milliseconds. */
    public const int LEFT_SECONDS = 10;

    public function __construct(private readonly BatchJobs $batch, private readonly EventPublisher $publisher, private readonly QueueManager $queues, private readonly TenantContext $tenant) {}

    /**
     * Runs $store and writes down what it sets off. Must run inside the batch's transaction; give what comes back to
     * queue() after the commit.
     *
     * @param  Closure(): list<object>  $store  returns the events to publish
     * @return array{id: string|null, jobs: list<array{queue: string, payload: string, at: int}>, events: list<object>}
     */
    public function of(?string $numberId, Closure $store): array
    {
        if (! $this->batch->available()) {
            return ['id' => null, 'jobs' => [], 'events' => $store()];
        }
        $jobs = $this->batch->record(function () use ($store): void {
            foreach ($store() as $event) {
                $this->batch->afterwards($event);
            }
        });
        if ($jobs === []) {
            return ['id' => null, 'jobs' => [], 'events' => []];
        }
        $id = (string) Str::uuid7();
        DB::table('whatsapp_reactions')->insert(['workspace_id' => $this->tenant->require(), 'id' => $id, 'number_id' => $numberId, 'jobs' => json_encode($jobs, JSON_THROW_ON_ERROR)]);

        return ['id' => $id, 'jobs' => $jobs, 'events' => []];
    }

    /**
     * After the commit.
     *
     * @param  array{id: string|null, jobs: list<array{queue: string, payload: string, at: int}>, events: list<object>}  $made
     * @param  (Closure(): void)|null  $alive  called after each event
     */
    public function queue(array $made, ?Closure $alive = null): void
    {
        foreach ($made['events'] as $event) {
            try {
                $this->publisher->publish($event);
            } catch (Throwable $e) {
                report($e); // the others are published all the same
            }
            if ($alive !== null) {
                $alive();
            }
        }
        if ($made['id'] !== null) {
            $this->push($made['id'], $made['jobs']);
            DB::table('whatsapp_reactions')->where('workspace_id', $this->tenant->require())->where('id', $made['id'])->delete();
        }
    }

    /**
     * Queues what killed workers left, oldest batch first. Of a number: only while its lock is held (NumberLock), or its own
     * worker's row could be meant. Of statuses (null): after LEFT_SECONDS.
     */
    public function queueLeftBehind(?string $numberId): void
    {
        DB::transaction(function () use ($numberId): void {
            $rows = DB::table('whatsapp_reactions')->where('workspace_id', $this->tenant->require())
                ->when($numberId !== null, fn ($q) => $q->where('number_id', $numberId), fn ($q) => $q->whereNull('number_id')->whereRaw('created_at < now() - make_interval(secs => ?)', [self::LEFT_SECONDS])->limit(100))
                ->orderBy('id')->lock('for update skip locked')->get(['id', 'jobs']);
            foreach ($rows as $row) {
                $this->push((string) $row->id, json_decode((string) $row->jobs, true, flags: JSON_THROW_ON_ERROR));
            }
            if ($rows->isNotEmpty()) {
                DB::table('whatsapp_reactions')->where('workspace_id', $this->tenant->require())->whereIn('id', $rows->pluck('id')->all())->delete();
            }
        });
    }

    /** @param list<array{queue: string, payload: string, at: int}> $jobs */
    private function push(string $id, array $jobs): void
    {
        $queue = $this->queues->connection();
        assert($queue instanceof RecoveringRedisQueue);
        $queue->pushTogether($id, $jobs);
    }
}
