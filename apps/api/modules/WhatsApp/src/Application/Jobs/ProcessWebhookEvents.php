<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Database\Kept;
use App\Support\Queue\UniqueWhenQueued;
use App\Support\Realtime\Live;
use App\Support\Tenancy\CarriesWorkspace;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Exceptions\NumberTaken;
use Modules\WhatsApp\Application\NumberLock;
use Modules\WhatsApp\Application\Reactions;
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
 *    stored and answered first. So a number's deliveries are taken under its lock (NumberLock), one batch at a time, and
 *    what the batch sets off is queued before the lock goes (Reactions: also when the worker is killed in between). A job that finds the lock taken goes on to another number and
 *    never waits. No wake-up is lost: a delivery is stored before its job tries the lock, and the holder looks for more
 *    *after* it let go of the lock (the loop below), so one of the two always sees it.
 *  - **Statuses, in any order.** Deliveries with nothing else (`only_statuses`) take no lock: they are claimed with SKIP
 *    LOCKED, one batch for every round of messages, so they never hold up a customer's message by more than a batch.
 *
 * A delivery that fails is tried twice at once, then again later on its own, and parked after MAX_ATTEMPTS; the ones
 * after it don't wait for it.
 *
 * **A killed worker** says nothing, and its job comes back after a minute. So whoever stores a delivery also queues a
 * second look some seconds later (wake()): this same job with a delay, and one more after it for as long as something waits. It
 * takes only what nobody has tried yet: what failed has its own time.
 */
final class ProcessWebhookEvents implements CarriesWorkspace, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use UniqueWhenQueued;

    public const BATCH = 500;

    public const MAX_ATTEMPTS = 5;

    /** Takes no new batch after this and leaves the rest to a fresh job: workers stop a job after 60 seconds. */
    private const int RUN_SECONDS = 30;

    /** The second look, after a delivery was stored and then for as long as one waits. */
    private const int LOOK_AGAIN_SECONDS = 3;

    public int $tries = 5;

    public int $uniqueFor = 120;

    /** @var list<int> */
    public array $backoff = [5, 30, 120, 600];

    /** @var list<string> deliveries that failed in this run: not taken again by it */
    private array $failed = [];

    /** @var array<string, true> the numbers (and '' for statuses) with reactions that a killed worker left */
    private array $left = [];

    public function __construct(public readonly string $workspaceId)
    {
        $this->onQueue((string) config('whatsapp.queue', 'default'));
    }

    /** Deliveries of this workspace were stored: a job now, and a second look in case its worker dies. */
    public static function wake(string $workspaceId): void
    {
        self::dispatch($workspaceId);
        self::lookAgain($workspaceId);
    }

    /** The delay alone tells the two apart: the release before knows this job, and would fail one of another class. */
    private static function lookAgain(string $workspaceId): void
    {
        if (self::queueRunsInline(null)) {
            return; // it would run now, not later
        }
        $look = new self($workspaceId);
        $look->uniqueFor = 10 * self::LOOK_AGAIN_SECONDS;
        dispatch($look->delay(self::LOOK_AGAIN_SECONDS));
    }

    public function workspaceId(): string
    {
        return $this->workspaceId;
    }

    public function uniqueId(): string
    {
        return 'whatsapp-webhooks:'.$this->workspaceId.($this->delay === null ? '' : ':again');
    }

    public function handle(WebhookBatchProcessor $processor, Reactions $reactions, TenantContext $context): void
    {
        $context->run($this->workspaceId, function () use ($processor, $reactions): void {
            $until = hrtime(true) + self::RUN_SECONDS * 1_000_000_000;
            $waiting = $this->waiting();
            if ($waiting !== [] && $this->isLook()) {
                self::lookAgain($this->workspaceId); // before the work: this worker can die, too
            }
            do {
                $worked = false;
                foreach ($waiting ?? $this->waiting() as $numberId) {
                    $worked = ($numberId === null ? $this->statuses($processor, $reactions) : $this->messages($numberId, $processor, $reactions)) || $worked;
                }
                $waiting = null;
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

    /** A second look, not yet tried again after a failure. */
    private function isLook(): bool
    {
        return $this->delay !== null && $this->attempts() === 1;
    }

    /** Takes the deliveries that were tried fewer times than this. */
    private function triedLessThan(): int
    {
        return $this->isLook() ? 1 : self::MAX_ATTEMPTS;
    }

    /** One batch of a number's messages. False when another job has the number: it will see what we came for. */
    private function messages(string $numberId, WebhookBatchProcessor $processor, Reactions $reactions): bool
    {
        $lock = NumberLock::take($numberId);
        if ($lock === null) {
            return false;
        }
        try {
            if (isset($this->left[$numberId])) {
                $reactions->queueLeftBehind($numberId);
            }
            $this->drainOnce($processor, $reactions, $numberId, $lock);
        } catch (NumberTaken) {
            return true; // our connection broke, nothing of it is stored: take the number again, if nobody else did
        } finally {
            $lock->release();
        }

        return true; // even if nothing was there: whoever was turned away meanwhile counts on us to look again
    }

    /** One batch of statuses, of any number, in any order. */
    private function statuses(WebhookBatchProcessor $processor, Reactions $reactions): bool
    {
        if (isset($this->left[''])) {
            $reactions->queueLeftBehind(null);
        }

        return $this->drainOnce($processor, $reactions, null) === self::BATCH;
    }

    /** @param string|null $numberId the number whose messages to take; null: a batch of statuses, of any number */
    private function drainOnce(WebhookBatchProcessor $processor, Reactions $reactions, ?string $numberId, ?NumberLock $lock = null): int
    {
        $claimed = 0;
        $made = null;

        try {
            DB::transaction(function () use ($processor, $reactions, $numberId, $lock, &$claimed, &$made): void {
                $lock?->reading();
                $events = $this->claim(self::BATCH, $numberId, $reactions);
                $claimed = count($events);

                if ($events === []) {
                    return;
                }

                $made = $this->apply($processor, $reactions, $numberId, $events);
                $lock?->committing();
            }, attempts: 3); // batches lock in a fixed order, but the sweep and deletions in theirs: after a deadlock, once more
        } catch (NumberTaken $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return $this->oneByOne($processor, $reactions, $numberId, $lock);
        }
        if ($made !== null) {
            $reactions->queue($made);
        }

        return $claimed;
    }

    /**
     * Fallback when a batch fails: isolate the bad delivery so the others still go through. What each one sets off is
     * queued before the next is taken: what a customer's second message sets off never comes before the first one's.
     */
    private function oneByOne(WebhookBatchProcessor $processor, Reactions $reactions, ?string $numberId, ?NumberLock $lock): int
    {
        $count = 0;

        foreach (range(1, self::BATCH) as $_) {
            $failed = null;
            $made = null;

            $done = DB::transaction(function () use ($processor, $reactions, $numberId, $lock, &$made, &$failed): bool {
                $lock?->reading();
                $events = $this->claim(1, $numberId, $reactions);

                if ($events === []) {
                    return false;
                }

                $apply = function () use ($processor, $reactions, $numberId, $events, $lock): array {
                    $lock?->reading(); // the first try may have lost the connection, and the number with it

                    return DB::transaction(fn (): array => $this->apply($processor, $reactions, $numberId, $events));
                };
                try {
                    // twice at once: what a passing fault stopped (a deadlock) keeps its place before the next delivery
                    $made = rescue($apply, $apply, report: false);
                } catch (NumberTaken $e) {
                    throw $e;
                } catch (Throwable $e) {
                    $failed = $e;
                    $this->failed[] = $events[0]->id;
                    WebhookEvent::query()->whereKey($events[0]->id)->update([
                        'attempts' => DB::raw('attempts + 1'),
                        'last_error' => Str::limit($e->getMessage(), 1000),
                    ]);
                }
                $lock?->committing();

                return true;
            });

            if (! $done) {
                break;
            }

            $count++;

            if ($made !== null) {
                $reactions->queue($made);
            }
            if ($failed !== null) {
                report($failed);
            }
        }

        return $count;
    }

    /**
     * @param  list<WebhookEvent>  $events
     * @return array{id: string|null, jobs: list<array{queue: string, payload: string, at: int}>, events: list<object>} what it sets off (Reactions)
     */
    private function apply(WebhookBatchProcessor $processor, Reactions $reactions, ?string $numberId, array $events): array
    {
        return $reactions->of($numberId, function () use ($processor, $events): array {
            $published = $processor->process($events, $this->workspaceId);
            $this->markProcessed($events);

            return $published;
        });
    }

    /**
     * What waits in this workspace: the numbers with deliveries to apply in order (one probe per number of
     * whatsapp_webhook_events_ordered_idx: the oldest one, where an `exists` read the whole backlog), then null when there
     * are statuses. And what a killed worker left between its commit and the queue (Reactions), in $left.
     *
     * @return list<string|null>
     */
    private function waiting(): array
    {
        $failed = Kept::array($this->failed);
        $rows = Kept::select(<<<'SQL'
            select n.id, l.behind from whatsapp_numbers n left join lateral (
                select true as waits from whatsapp_webhook_events e
                where e.number_id = n.id and e.processed_at is null and not e.only_statuses and e.attempts < ? and e.id <> all(?::uuid[])
                order by e.created_at, e.id limit 1
            ) w on true cross join lateral (
                select exists (select 1 from whatsapp_reactions r where r.workspace_id = n.workspace_id and r.number_id = n.id) as behind
            ) l
            where w.waits or l.behind
            union all
            select null, s.behind from (
                select exists (
                    select 1 from whatsapp_webhook_events e
                    where e.processed_at is null and e.only_statuses and e.attempts < ? and e.id <> all(?::uuid[])
                ) as waits, exists (
                    select 1 from whatsapp_reactions r where r.workspace_id = ? and r.number_id is null and r.created_at < now() - make_interval(secs => ?)
                ) as behind
            ) s
            where s.waits or s.behind
            SQL, [$this->triedLessThan(), $failed, $this->triedLessThan(), $failed, $this->workspaceId, Reactions::LEFT_SECONDS]);

        $this->left = [];
        foreach ($rows as $r) {
            if ($r->behind) {
                $this->left[(string) $r->id] = true;
            }
        }

        return array_map(fn (\stdClass $r): ?string => $r->id === null ? null : (string) $r->id, array_values($rows));
    }

    /** @return list<WebhookEvent> oldest first; of one moment, in the order they were stored (ids are UUIDv7) */
    private function claim(int $limit, ?string $numberId, Reactions $reactions): array
    {
        $columns = 'e.id, e.workspace_id, e.number_id, e.provider, e.payload, e.attempts, e.created_at';
        $limits = 'e.processed_at is null and e.workspace_id = ? and e.attempts < ? and e.id <> all(?::uuid[]) order by e.created_at, e.id limit ? for update of e skip locked';
        $bindings = [$this->workspaceId, $this->triedLessThan(), Kept::array($this->failed), $limit];
        $rows = $numberId === null
            ? Kept::select("select {$columns} from whatsapp_webhook_events e where e.only_statuses and {$limits}", $bindings)
            // left behind since waiting() looked: it comes before what these deliveries set off
            : Kept::select("select {$columns}, exists (select 1 from whatsapp_reactions r where r.workspace_id = ? and r.number_id = ?) as behind"
                ." from whatsapp_webhook_events e where e.number_id = ? and not e.only_statuses and {$limits}", [$this->workspaceId, $numberId, $numberId, ...$bindings]);
        $events = array_values(WebhookEvent::hydrate($rows)->all());
        if ($events !== [] && $numberId !== null && $events[0]->getAttribute('behind') === true) {
            $reactions->queueLeftBehind($numberId);
        }

        return $events;
    }

    /**
     * Marks the batch processed and, in the same statement, the first delivery for a number proves its webhook works
     * (#48: `webhook_verified_at`, set once).
     *
     * @param  list<WebhookEvent>  $events
     */
    private function markProcessed(array $events): void
    {
        $ids = Kept::array(array_map(fn (WebhookEvent $e): string => $e->id, $events));
        $numbers = Kept::array(array_unique(array_map(fn (WebhookEvent $e): string => $e->number_id, $events)));
        // the claim took them oldest first: only the months between the first and the last are looked at. And all of it through a select:
        // PostgreSQL then takes the plan it kept; with the bare values it finds one for just these cheaper, and makes it each time
        [$first, $last] = [$events[0]->getRawOriginal('created_at'), $events[count($events) - 1]->getRawOriginal('created_at')];

        $verified = Kept::select(<<<'SQL'
            with /* live: whatsapp_webhook_events */ verified as (
                update whatsapp_numbers set webhook_verified_at = now() where id = any(?::uuid[]) and webhook_verified_at is null returning id
            ), done as (
                update whatsapp_webhook_events set processed_at = now(), attempts = attempts + 1, last_error = null
                where id = any(array(select unnest(?::uuid[]))) and created_at between (select ?::timestamptz) and (select ?::timestamptz)
            )
            select id from verified
            SQL, [$numbers, $ids, $first, $last]);
        // the numbers are named with every batch of messages and change with the first: their screens (and the open inbox) hear only of that one
        if ($verified !== []) {
            Live::wrote(['whatsapp_numbers']);
        }
    }
}
