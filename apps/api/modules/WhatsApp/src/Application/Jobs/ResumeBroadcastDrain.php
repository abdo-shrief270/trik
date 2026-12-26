<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Cache\Durable;
use App\Support\Queue\CampaignQueue;
use App\Support\Queue\UniqueWhenQueued;
use Illuminate\Bus\Queueable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;

/**
 * A drain the stall wake queues (SendBroadcast::resume, the campaigns tick when a broadcast's counters stopped moving):
 * the same work as DrainBroadcast, but unique per broadcast and slot (1…whatsapp.broadcast_drains). During a long outage
 * the drains wait out the provider (released, retrying for 12 hours) and the counters don't move, so the tick wakes the
 * broadcast every minute: without this, each wake added `broadcast_drains` more jobs, thousands over an outage. While a
 * slot's job is queued, waiting or retrying, a new one for that slot is dropped. The lock is on the durable store and
 * lasts at most UNIQUE_FOR seconds (a job lost with its lock frees the slot after that); on the `sync` and `null`
 * drivers nothing waits in a queue, so no lock is taken (UniqueWhenQueued).
 */
final class ResumeBroadcastDrain implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use DrainsBroadcastSends;
    use InteractsWithQueue;
    use Queueable;
    use UniqueWhenQueued;

    public const int UNIQUE_FOR = 1800;

    public int $uniqueFor = self::UNIQUE_FOR;

    public function __construct(
        public readonly string $numberId,
        public readonly string $broadcastId,
        public readonly TemplateMessage $template,
        public readonly int $slot = 1,
    ) {
        $this->onQueue(CampaignQueue::of($broadcastId));
    }

    public function uniqueId(): string
    {
        return $this->broadcastId.':'.$this->slot;
    }

    /** The durable store when the job really waits in a queue; on `sync` / `null` no lock at all (UniqueWhenQueued). */
    public function uniqueVia(): Repository
    {
        return self::queueRunsInline($this->connection ?? null) ? new CacheRepository(new ArrayStore) : Durable::store();
    }
}
