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
 * Sends a broadcast's queued messages from one number, many at once and at the number's own rate (BroadcastRun). Each send is begun in the
 * database before its request goes out: begun by one run only (FOR UPDATE SKIP LOCKED, the attempt counted, a lease), and only while it is
 * still queued. So parallel drains never take the same send, a cancelled broadcast stops at once, and a retried or duplicated
 * job never sends twice.
 *
 * At most once: if a worker dies while messages are at the provider (attempt counted, no outcome written), those sends are "in doubt": once
 * their lease is over a run marks them failed (`send-outcome-unknown`) instead of sending them again, because the customers may
 * already have them. The same when WhatsApp gives no clear answer (ProviderRequestFailed::$mayHaveArrived). Only what it certainly didn't take is
 * tried again.
 *
 * It never keeps a worker from others: its queue is the campaign's own, served when nothing else waits, and a run ends after
 * a second when something does (CampaignQueue), also while its calls are open.
 *
 * Memory is flat: a hundred calls at most, whatever the broadcast's size. The broadcast's counters (whatsapp_broadcast_stats)
 * move in the transaction that writes the sends' outcomes (BroadcastCounters). The job itself is in DrainsBroadcastSends (shared with ResumeBroadcastDrain).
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

    /** Sends handed to the Go dispatcher are its own for this long (a run here: BroadcastSends::LEASE_SECONDS). */
    public const LEASE_SECONDS = 300;

    /** A run begins nothing after this long (the default worker kills a job at 60 s; a call takes 15 s at most). */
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
