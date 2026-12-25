<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\WebhookBatchProcessor;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Throwable;

/**
 * Drains a workspace's pending webhook deliveries in batches.
 *
 * At most one job per workspace waits in the queue (unique until it starts), so under load deliveries pile up and get
 * processed 500 at a time; at low load a batch is just one delivery. Several jobs may run beside each other:
 *
 *  - **Customers' messages, in order per number.** Two batches of one number must not overlap, or the later one could be
 *    stored and answered first. So a number's deliveries are taken under its lock, one batch at a time, and the batch's
 *    events are published before the lock goes. A job that finds the lock taken goes on to another number and never
 *    waits. No wake-up is lost: a delivery is stored before its job tries the lock, and the holder looks for more *after*
 *    it let go of the lock (the loop below), so one of the two always sees it.
 *  - **Statuses, in any order.** Deliveries with nothing else (`only_statuses`) take no lock: they are claimed with SKIP
 *    LOCKED, one batch for every round of messages, so they never hold up a customer's message by more than a batch.
 *
 * A delivery that fails is tried twice at once, then again later on its own, and parked after MAX_ATTEMPTS; the ones
 * after it don't wait for it.
 */
final class ProcessWebhookEvents implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const BATCH = 500;

    public const MAX_ATTEMPTS = 5;

    /** Takes no new batch after this and leaves the rest to a fresh job: workers stop a job after 60 seconds. */
    private const int RUN_SECONDS = 30;

    /** Longer than any job lives, so it only runs out by itself when its worker was killed. */
    private const int LOCK_SECONDS = 75;

    public int $tries = 5;

    public int $uniqueFor = 120;

    /** @var list<int> */
    public array $backoff = [5, 30, 120, 600];

    /** @var list<string> deliveries that failed in this run: not taken again by it */
    private array $failed = [];

    public function __construct(public readonly string $workspaceId)
    {
        $this->onQueue((string) config('whatsapp.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'whatsapp-webhooks:'.$this->workspaceId;
    }

    public static function lockName(string $numberId): string
    {
        return 'whatsapp-drain:'.$numberId;
    }

    public function handle(WebhookBatchProcessor $processor, EventPublisher $publisher, TenantContext $context): void
    {
        $context->run($this->workspaceId, function () use ($processor, $publisher): void {
            $until = hrtime(true) + self::RUN_SECONDS * 1_000_000_000;
            do {
                $worked = false;
                foreach ($this->waiting() as $numberId) {
                    $worked = ($numberId === null
                        ? $this->drainOnce($processor, $publisher, null) === self::BATCH
                        : $this->messages($numberId, $processor, $publisher)) || $worked;
                }
            } while ($worked && hrtime(true) < $until);

            if ($worked) {
                self::dispatch($this->workspaceId); // more may be waiting: a fresh job
            }
            if ($this->failed !== []) {
                // try the failed ones again later, with backoff; each is parked after MAX_ATTEMPTS
                $this->release(min(600, 30 * max(1, $this->attempts())));
            }
        });
    }

    /** One batch of a number's messages. False when another job has the number: it will see what we came for. */
    private function messages(string $numberId, WebhookBatchProcessor $processor, EventPublisher $publisher): bool
    {
        $lock = Cache::lock(self::lockName($numberId), self::LOCK_SECONDS);
        if (! $lock->get()) {
            return false;
        }
        try {
            $this->drainOnce($processor, $publisher, $numberId);
        } finally {
            $lock->release();
        }

        return true; // even if nothing was there: whoever was turned away meanwhile counts on us to look again
    }

    /** @param string|null $numberId the number whose messages to take; null: a batch of statuses, of any number */
    private function drainOnce(WebhookBatchProcessor $processor, EventPublisher $publisher, ?string $numberId): int
    {
        $claimed = 0;
        $published = [];

        try {
            try {
                DB::transaction(function () use ($processor, $numberId, &$claimed, &$published): void {
                    $events = $this->claim(self::BATCH, $numberId);
                    $claimed = count($events);

                    if ($events === []) {
                        return;
                    }

                    $published = $processor->process($events, $this->workspaceId);
                    $this->markProcessed($events);
                }, attempts: 3); // messages are locked in a fixed order; two batches can still meet on campaigns' counters (a deadlock): once more
            } catch (Throwable $e) {
                report($e);
                $processor->settle();
                $published = [];
                $claimed = $this->oneByOne($processor, $publisher, $numberId);
            }

            foreach ($published as $event) {
                $publisher->publish($event);
            }
        } finally {
            $processor->settle();
        }

        return $claimed;
    }

    /**
     * Fallback when a batch fails: isolate the bad delivery so the others still go through. Each one's events are
     * published before the next is taken: what a customer's second message sets off never comes before the first one's.
     */
    private function oneByOne(WebhookBatchProcessor $processor, EventPublisher $publisher, ?string $numberId): int
    {
        $count = 0;

        foreach (range(1, self::BATCH) as $_) {
            $failed = null;
            $published = [];

            $done = DB::transaction(function () use ($processor, $numberId, &$published, &$failed): bool {
                $events = $this->claim(1, $numberId);

                if ($events === []) {
                    return false;
                }

                try {
                    // twice at once: what a passing fault stopped (a deadlock) keeps its place before the next delivery
                    $published = rescue(fn (): array => $this->apply($processor, $events), fn (): array => $this->apply($processor, $events), report: false);
                } catch (Throwable $e) {
                    $failed = $e;
                    $this->failed[] = $events[0]->id;
                    WebhookEvent::query()->whereKey($events[0]->id)->update([
                        'attempts' => DB::raw('attempts + 1'),
                        'last_error' => Str::limit($e->getMessage(), 1000),
                    ]);
                }

                return true;
            });

            if (! $done) {
                break;
            }

            $count++;

            foreach ($published as $event) {
                $publisher->publish($event);
            }
            $processor->settle();

            if ($failed !== null) {
                report($failed);
            }
        }

        return $count;
    }

    /**
     * @param  list<WebhookEvent>  $events
     * @return list<object>
     */
    private function apply(WebhookBatchProcessor $processor, array $events): array
    {
        return DB::transaction(function () use ($processor, $events): array {
            $published = $processor->process($events, $this->workspaceId);
            $this->markProcessed($events);

            return $published;
        });
    }

    /**
     * What waits in this workspace: the numbers with deliveries to apply in order (one probe per number of
     * whatsapp_webhook_events_ordered_idx: the oldest one, where an `exists` read the whole backlog), then null when there
     * are statuses.
     *
     * @return list<string|null>
     */
    private function waiting(): array
    {
        $failed = '{'.implode(',', $this->failed).'}';
        $rows = DB::select(<<<'SQL'
            select n.id from whatsapp_numbers n cross join lateral (
                select 1 from whatsapp_webhook_events e
                where e.number_id = n.id and e.processed_at is null and not e.only_statuses and e.attempts < ? and e.id <> all(?::uuid[])
                order by e.created_at, e.id limit 1
            ) w
            union all
            select null where exists (
                select 1 from whatsapp_webhook_events e
                where e.processed_at is null and e.only_statuses and e.attempts < ? and e.id <> all(?::uuid[])
            )
            SQL, [self::MAX_ATTEMPTS, $failed, self::MAX_ATTEMPTS, $failed]);

        return array_map(fn (\stdClass $r): ?string => $r->id === null ? null : (string) $r->id, array_values($rows));
    }

    /** @return list<WebhookEvent> oldest first; of one moment, in the order they were stored (ids are UUIDv7) */
    private function claim(int $limit, ?string $numberId): array
    {
        return array_values(WebhookEvent::query()
            ->whereNull('processed_at')
            ->when($numberId !== null, fn ($q) => $q->where('number_id', $numberId)->whereRaw('not only_statuses'), fn ($q) => $q->whereRaw('only_statuses'))
            ->when($this->failed !== [], fn ($q) => $q->whereNotIn('id', $this->failed))
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->orderBy('created_at')->orderBy('id')
            ->limit($limit)
            ->lock('for update skip locked')
            ->get()
            ->all());
    }

    /**
     * Marks the batch processed and, in the same statement, the first delivery for a number proves its webhook works
     * (#48: `webhook_verified_at`, set once).
     *
     * @param  list<WebhookEvent>  $events
     */
    private function markProcessed(array $events): void
    {
        $ids = '{'.implode(',', array_map(fn (WebhookEvent $e): string => $e->id, $events)).'}';
        $numbers = '{'.implode(',', array_unique(array_map(fn (WebhookEvent $e): string => $e->number_id, $events))).'}';

        DB::update(<<<'SQL'
            with verified as (
                update whatsapp_numbers set webhook_verified_at = now() where id = any(?::uuid[]) and webhook_verified_at is null
            )
            update whatsapp_webhook_events set processed_at = now(), attempts = attempts + 1, last_error = null
            where id = any(?::uuid[])
            SQL, [$numbers, $ids]);
    }
}
