<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Application\Jobs\ContinueCampaignJob;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\WhatsApp\Application\BroadcastStats;
use Modules\WhatsApp\Application\SendBroadcast;

/**
 * Campaigns that are sending, every minute (the tick): completed once nothing of theirs is queued any more (sent,
 * failed or cancelled; deliveries and reads keep counting after that), and their drain jobs queued again when the
 * counters haven't moved for STALL_MINUTES with messages still queued (a lost job, a worker restart). A campaign sent
 * in parts stays `sending` between parts: its next part is queued when due (ContinueCampaignJob), and it completes only
 * once no recipient is left.
 */
final class CampaignProgress
{
    public const int STALL_MINUTES = 5;

    public function __construct(
        private readonly CampaignLifecycle $lifecycle,
        private readonly BroadcastStats $stats,
        private readonly SendBroadcast $broadcasts,
    ) {}

    /**
     * @param  list<string>  $campaignIds  campaigns of the active workspace
     * @return array{completed: int, resumed: int, continued: int}
     */
    public function check(array $campaignIds): array
    {
        $completed = 0;
        $resumed = 0;
        $continued = 0;
        $stats = $this->stats->many($campaignIds);

        foreach (Campaign::query()->whereIn('id', $campaignIds)->where('status', CampaignStatus::Sending)->get() as $campaign) {
            $counts = $stats[$campaign->id] ?? null;

            if (CampaignParts::due($campaign)) {
                ContinueCampaignJob::dispatch($campaign->id);
                $continued++;
            }

            if (($counts === null || $counts->queued <= 0) && $campaign->remaining_count === 0) {
                $completed += DB::transaction(function () use ($campaign, $counts): int {
                    $locked = $this->lifecycle->lock($campaign->id);
                    if ($locked === null || $locked->status !== CampaignStatus::Sending || $locked->remaining_count > 0) {
                        return 0;
                    }
                    $this->lifecycle->move($locked, CampaignStatus::Completed, 'completed', ['completed_at' => now()], audit: [
                        'sent' => $counts?->toApi()['reached']['sent'] ?? 0,
                        'failed' => $counts->failed ?? 0,
                    ]);

                    return 1;
                });
            } elseif ($counts !== null && $counts->queued > 0 && $counts->updatedAt->lessThan(now()->subMinutes(self::STALL_MINUTES))) {
                $this->broadcasts->resume($campaign->number_id, $campaign->id, CampaignTemplates::message($campaign));
                $resumed++;
            }
        }

        return ['completed' => $completed, 'resumed' => $resumed, 'continued' => $continued];
    }
}
