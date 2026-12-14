<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\WhatsApp\Application\CancelBroadcast;

/**
 * Cancels a draft, a scheduled campaign or one that is sending. Sending: every message still queued is cancelled in
 * the same transaction (CancelBroadcast), so no further batch goes out; messages already sent keep their statuses.
 * A start in progress holds the row: the cancel waits for it, then stops what it queued.
 */
final class CancelCampaign
{
    public function __construct(private readonly CampaignLifecycle $lifecycle, private readonly CancelBroadcast $broadcasts) {}

    /** @throws Problem 409 campaign-state once it has ended */
    public function handle(string $campaignId, ?string $actorId): Campaign
    {
        Campaign::query()->findOrFail($campaignId);

        return DB::transaction(function () use ($campaignId, $actorId): Campaign {
            $campaign = $this->lifecycle->lock($campaignId) ?? throw Problem::notFound();
            if ($campaign->status->isFinal()) {
                throw CampaignLifecycle::wrongState($campaign);
            }

            $stopped = $campaign->status === CampaignStatus::Sending ? $this->broadcasts->handle($campaign->id) : 0;
            $this->lifecycle->move($campaign, CampaignStatus::Cancelled, 'cancelled', ['cancelled_at' => now(), 'updated_by' => $actorId], $actorId, ['sends_cancelled' => $stopped]);

            return $campaign;
        });
    }
}
