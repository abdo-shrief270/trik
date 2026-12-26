<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application\Jobs;

use App\Support\Queue\CampaignQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Modules\Campaigns\Application\CampaignParts;
use Modules\Campaigns\Domain\StartOutcome;

/**
 * Sends the next part of a campaign sent in parts (CampaignParts) in its workspace (QueueTenancy). Queued by the tick
 * when a part is due; unique per campaign while queued, and CampaignParts' row lock and due check make a second run a
 * no-op anyway.
 */
final class ContinueCampaignJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $campaignId)
    {
        $this->onQueue(CampaignQueue::of($campaignId));
    }

    public function uniqueId(): string
    {
        return $this->campaignId;
    }

    /** The provider may be down for a while: the tick queues it again after this anyway. */
    public function retryUntil(): Carbon
    {
        return now()->addMinutes(30);
    }

    public function handle(CampaignParts $parts): void
    {
        $outcome = $parts->handle($this->campaignId);
        if ($outcome === StartOutcome::Retry) {
            $this->release(60);
        } elseif ($outcome === StartOutcome::Filling) {
            $this->release(1); // a big day's part, a chunk per transaction: go on (the job stays unique meanwhile)
        }
    }
}
