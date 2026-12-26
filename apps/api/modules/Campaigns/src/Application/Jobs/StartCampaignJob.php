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
use Modules\Campaigns\Application\StartCampaign;
use Modules\Campaigns\Domain\StartOutcome;

/**
 * Starts one campaign (StartCampaign) in its workspace (QueueTenancy). Queued by "send" for an immediate start and by
 * the tick for due ones; unique per campaign while queued, and StartCampaign's row lock makes a second start a no-op
 * anyway.
 */
final class StartCampaignJob implements ShouldBeUnique, ShouldQueue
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

    public function handle(StartCampaign $start): void
    {
        $outcome = $start->handle($this->campaignId);
        if ($outcome === StartOutcome::Retry) {
            $this->release(60);
        } elseif ($outcome === StartOutcome::Preparing) {
            $this->release(1); // a big audience written in steps (#554): go on (the job stays unique meanwhile)
        }
    }
}
