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
 * A start in progress holds the row: the cancel waits for it, then stops what it queued. The parts not sent yet of a
 * campaign sent in parts are dropped with it; remaining() drops only those.
 */
final class CancelCampaign
{
    public function __construct(
        private readonly CampaignLifecycle $lifecycle,
        private readonly CancelBroadcast $broadcasts,
        private readonly CampaignRecipients $recipients,
    ) {}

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
            // the parts not sent yet, or the audience a start in steps has written so far (#554)
            $dropped = $campaign->remaining_count > 0 || $campaign->prepare_state !== null ? $this->recipients->clear($campaign->id) : 0;
            $this->lifecycle->move($campaign, CampaignStatus::Cancelled, 'cancelled', ['cancelled_at' => now(), 'updated_by' => $actorId,
                'remaining_count' => 0, 'next_part_at' => null, 'prepare_state' => null], $actorId, ['sends_cancelled' => $stopped, 'remaining_cancelled' => $dropped]);

            return $campaign;
        });
    }

    /**
     * Cancels the parts of a campaign sent in parts that haven't gone out yet: what is queued today keeps sending, and
     * the campaign completes once it has drained. 409 `campaign-no-remaining-parts` when there are none (not sent in
     * parts, all parts queued, or already cancelled); 409 `campaign-state` once it has ended.
     *
     * @throws Problem
     */
    public function remaining(string $campaignId, ?string $actorId): Campaign
    {
        Campaign::query()->findOrFail($campaignId);

        return DB::transaction(function () use ($campaignId, $actorId): Campaign {
            $campaign = $this->lifecycle->lock($campaignId) ?? throw Problem::notFound();
            if ($campaign->status !== CampaignStatus::Sending) {
                throw CampaignLifecycle::wrongState($campaign);
            }
            if ($campaign->remaining_count === 0) {
                throw Problem::conflict('campaign-no-remaining-parts', 'This campaign has no parts left to send.');
            }
            $dropped = $this->recipients->clear($campaign->id);
            $campaign->forceFill(['remaining_count' => 0, 'next_part_at' => null, 'parts_estimated' => $campaign->part,
                'remaining_cancelled_at' => now(), 'updated_by' => $actorId, 'updated_at' => now()])->save();
            $this->lifecycle->record($campaign, 'remaining_cancelled', $actorId, ['part' => $campaign->part, 'recipients' => $dropped]);

            return $campaign;
        });
    }
}
