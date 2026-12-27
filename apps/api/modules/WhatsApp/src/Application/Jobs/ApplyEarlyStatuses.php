<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Application\LateReceipts;
use Modules\WhatsApp\Application\Reactions;
use Modules\WhatsApp\Application\WebhookBatchProcessor;

/**
 * Applies the statuses that came before their message's id was stored (`whatsapp_early_statuses`), now that it is.
 *
 * It asks which of them have a message by now, so nothing depends on who stores the id (a PHP drain, SendOutgoingMessage,
 * the Go dispatcher's function), in which order the two commit, or on one of them dying in between. Queued DELAY_SECONDS
 * after a batch kept some, one per workspace at a time, for those of the last minute; `whatsapp:sweep` queues a run over
 * all of them every minute while any are left (so what never gets a message is looked at about LIFE_MINUTES times).
 *
 * Once each: a status is deleted in the transaction that applies it, and two runs never take the same one. What has no
 * message after LIFE_MINUTES never will: it wasn't sent by Trik, or it is about a second copy of a message. Only one that names a single
 * message still to be tried again waits for that (two hours at most: whatsapp:sweep gives it up then).
 *
 * Before that LateReceipts gives a message that was given up without an answer its id, when one of these statuses names it.
 */
final class ApplyEarlyStatuses implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Outcomes are stored within milliseconds; the Go dispatcher tries again for as long as the database is away. */
    public const int DELAY_SECONDS = 2;

    public const int LIFE_MINUTES = 10;

    public const int BATCH = 500;

    /** As ProcessWebhookEvents: the rest goes to a fresh job. */
    private const int RUN_SECONDS = 30;

    public int $tries = 3;

    public int $uniqueFor = 60;

    /** @var list<int> */
    public array $backoff = [5, 30];

    public function __construct(public readonly string $workspaceId, public readonly bool $all = false)
    {
        $this->onQueue((string) config('whatsapp.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'whatsapp-early-statuses:'.($this->all ? 'all:' : '').$this->workspaceId;
    }

    public function handle(WebhookBatchProcessor $processor, Reactions $reactions, TenantContext $context, LateReceipts $late): void
    {
        $context->run($this->workspaceId, function () use ($processor, $reactions, $late): void {
            $late->match(); // committed before the look at them, so they are applied in this very run
            $until = hrtime(true) + self::RUN_SECONDS * 1_000_000_000;
            $last = null;
            do {
                // three times: messages and counters are locked in a fixed order, but the sweep and deletions take them in theirs (a deadlock)
                [$made, $taken, $last] = DB::transaction(function () use ($processor, $reactions, $last): array {
                    $taken = 0;
                    $made = $reactions->of(null, function () use ($processor, &$last, &$taken): array {
                        ['events' => $events, 'taken' => $taken, 'last' => $last] = $processor->processEarly($this->workspaceId, self::BATCH, $last, $this->all);

                        return $events;
                    });

                    return [$made, $taken, $last];
                }, attempts: 3);
                $reactions->queue($made);
                if ($taken < self::BATCH) {
                    if ($this->all) {
                        // only right after a look at all of them: a status never ages out because the queue was away. One that
                        // another run is applying is left to it, and so is one that names a message whose next try is still to come (a
                        // paused number, workers that were away): without it LateReceipts::has() knows nothing, and it is sent twice. Not `not exists`,
                        // which PostgreSQL makes a join of
                        DB::delete('delete from whatsapp_early_statuses where workspace_id = ? and id = any(array(select e.id from whatsapp_early_statuses e'
                            .' where e.workspace_id = ? and e.created_at < now() - make_interval(mins => ?)'
                            ." and (select m.status from whatsapp_messages m where m.id = (e.statuses ->> 'row')::uuid limit 1) is distinct from 'queued' for update of e skip locked))", [$this->workspaceId, $this->workspaceId, self::LIFE_MINUTES]);
                    }

                    return;
                }
            } while (hrtime(true) < $until);

            self::dispatch($this->workspaceId, $this->all);
        });
    }
}
