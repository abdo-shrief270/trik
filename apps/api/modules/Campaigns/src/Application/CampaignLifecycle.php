<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Events\EventPublisher;
use App\Support\Events\IntegrationEvent;
use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Workspaces\Application\AuditLog;

/**
 * Moves a campaign through its states (CampaignStatus::canMoveTo) and writes each move to the workspace audit log
 * (`campaign.<action>`, after the commit: the log lives in the catalog, the campaign on the workspace's shard).
 */
final class CampaignLifecycle
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * Locks the campaign's row for the rest of the caller's transaction and reads it again.
     */
    public function lock(string $campaignId): ?Campaign
    {
        return Campaign::query()->whereKey($campaignId)->lockForUpdate()->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $audit
     *
     * @throws Problem 409 campaign-state when the move isn't allowed from the current state
     */
    public function move(Campaign $campaign, CampaignStatus $to, string $action, array $attributes = [], ?string $actorId = null, array $audit = []): void
    {
        if (! $campaign->status->canMoveTo($to)) {
            throw self::wrongState($campaign);
        }

        $from = $campaign->status;
        $campaign->forceFill([...$attributes, 'status' => $to, 'updated_at' => now()])->save();
        $this->record($campaign, $action, $actorId, ['from' => $from->value, 'to' => $to->value, ...$audit]);
        $this->announce($campaign, $from, $to);
    }

    /** Webhooks (#285): started, completed, failed, cancelled; after commit. */
    private function announce(Campaign $campaign, CampaignStatus $from, CampaignStatus $to): void
    {
        $type = match (true) {
            $to === CampaignStatus::Sending && $from !== CampaignStatus::Sending => 'campaign.started',
            $to === CampaignStatus::Completed => 'campaign.completed',
            $to === CampaignStatus::Failed => 'campaign.failed',
            $to === CampaignStatus::Cancelled => 'campaign.cancelled',
            default => null,
        };
        if ($type === null) {
            return;
        }
        $event = new IntegrationEvent($campaign->workspace_id, $type, ['campaign' => [
            'id' => $campaign->id, 'name' => $campaign->name, 'status' => $to->value, 'previous_status' => $from->value,
        ]]);
        DB::afterCommit(fn () => app(EventPublisher::class)->publish($event));
    }

    /** @param array<string, mixed> $data */
    public function record(Campaign $campaign, string $action, ?string $actorId, array $data = []): void
    {
        $workspaceId = $campaign->workspace_id;
        $data = ['campaign_id' => $campaign->id, 'name' => $campaign->name, ...$data];

        DB::afterCommit(fn () => $this->audit->workspace($workspaceId, 'campaign.'.$action, $actorId, null, $data));
    }

    /**
     * A campaign that was due to start and couldn't: failed, with the reason the API would have given (code and
     * detail), never left in "scheduled" or "sending".
     */
    public function fail(string $campaignId, string $code, string $detail): void
    {
        DB::transaction(function () use ($campaignId, $code, $detail): void {
            $campaign = $this->lock($campaignId);

            if ($campaign !== null && $campaign->status === CampaignStatus::Scheduled) {
                if ($campaign->prepare_state !== null) {
                    DB::table('campaigns_pending_recipients')->where('campaign_id', $campaign->id)->delete(); // a start in steps (#554)
                }
                $this->move($campaign, CampaignStatus::Failed, 'failed', ['failed_at' => now(), 'failure' => ['code' => $code, 'detail' => $detail], 'prepare_state' => null], audit: ['code' => $code]);
            }
        });
    }

    public static function wrongState(Campaign $campaign): Problem
    {
        return Problem::make(409, 'campaign-state', "This campaign is {$campaign->status->value}: it can't do that now.", ['status' => $campaign->status->value]);
    }
}
