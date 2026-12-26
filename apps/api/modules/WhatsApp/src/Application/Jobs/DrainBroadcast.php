<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Queue\CampaignQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;

/**
 * Sends a broadcast's queued messages from one number, up to SendBroadcast::CHUNK a run, within the number's
 * messages-per-second limit. Each run claims its sends, CLAIM at a time (FOR UPDATE SKIP LOCKED, then a lease of LEASE_SECONDS), so
 * parallel drains never take the same send and a crashed run's sends come back when the lease ends. A send goes out
 * only if it is still queued at that moment (the attempt is counted by the same conditional update): a cancelled
 * broadcast stops at once, and a retried or duplicated job never sends twice. A full batch queues the next run.
 *
 * At most once: a run stops taking sends after RUN_SECONDS (well inside the worker's timeout and the lease), so a run
 * is never killed in the middle of a batch in normal operation and never outlives its lease. If a worker dies anyway
 * while a message is at the provider (attempt counted, no outcome written), that send is "in doubt": the next run marks
 * it failed (`send-outcome-unknown`) instead of sending it again, because the customer may already have it. The same when
 * WhatsApp gives no clear answer (ProviderRequestFailed::$mayHaveArrived). Only what it certainly didn't take is tried again.
 *
 * It never keeps a worker from others: its queue is the campaign's own, served when nothing else waits, and a run ends after
 * a second when something does (CampaignQueue).
 *
 * Memory is flat: a few sends at a time, whatever the broadcast's size. The broadcast's counters (whatsapp_broadcast_stats)
 * move in the transaction that writes a send's outcome (BroadcastCounters). The work itself is in DrainsBroadcastSends (shared with ResumeBroadcastDrain).
 *
 * Where `go_dispatcher` is on, a run plans instead of sending: BroadcastHandover gives the sends to the Go dispatcher
 * (ADR 0017), and this job comes back every few seconds until nothing is queued.
 */
final class DrainBroadcast implements ShouldQueue
{
    use Dispatchable;
    use DrainsBroadcastSends;
    use InteractsWithQueue;
    use Queueable;

    public const MAX_SEND_ATTEMPTS = 5;

    public const LEASE_SECONDS = 300;

    /** Sends leased at a time: about a second and a half of one worker's sending. */
    public const int CLAIM = 10;

    /** A run takes no new send after this long (the default worker kills a job at 60 s; a provider call takes ≤ 20 s). */
    public const RUN_SECONDS = 30;

    /** The error of a send that may have reached the customer, as services/internal/dispatch writes it too. */
    public const array IN_DOUBT = ['message' => 'The send stopped while the message was at WhatsApp; it is not sent again, so the customer never gets it twice.', 'retryable' => false, 'http_status' => null, 'code' => 'send-outcome-unknown'];

    public const array BLOCKED = ['message' => 'The customer is blocked: nothing automatic is sent to them.', 'retryable' => false, 'http_status' => null, 'code' => 'contact-blocked'];

    public function __construct(
        public readonly string $numberId,
        public readonly string $broadcastId,
        public readonly TemplateMessage $template,
    ) {
        $this->onQueue(CampaignQueue::of($broadcastId));
    }
}
