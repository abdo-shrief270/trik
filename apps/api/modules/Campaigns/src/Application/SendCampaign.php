<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Billing\BillingGate;
use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Application\Jobs\StartCampaignJob;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Contacts\Application\ContactConsents;
use Modules\WhatsApp\Application\BroadcastStats;

/**
 * "Send" on a draft: checks everything that can be checked now and refuses with a problem (the campaign stays a
 * draft), then schedules it, now or at `schedule_at`, moved out of quiet hours for marketing. The start itself is a
 * job (StartCampaignJob): the audience is frozen and queued there, never inside the request.
 */
final class SendCampaign
{
    public function __construct(
        private readonly CampaignTemplates $templates,
        private readonly CampaignLifecycle $lifecycle,
        private readonly CampaignClock $clock,
        private readonly ContactConsents $consents,
        private readonly BroadcastStats $stats,
        private readonly BillingGate $billing,
    ) {}

    /**
     * @throws Problem 402 billing-required (the trial ended without a plan, an invoice is unpaid past the grace period,
     *                 or the subscription was cancelled: #150, #149); 409 campaign-state (not a draft) / number-disconnected; 422 template-not-approved,
     *                 template-category-not-allowed, campaign-audience-empty; 403 broadcast-daily-cap;
     *                 503 templates-unavailable
     */
    public function handle(string $campaignId, ?CarbonImmutable $scheduleAt, ?string $actorId): Campaign
    {
        $campaign = Campaign::query()->findOrFail($campaignId);
        if ($campaign->status !== CampaignStatus::Draft) {
            throw CampaignLifecycle::wrongState($campaign);
        }
        // billing's limit (#150): new campaigns wait; scheduled and running ones go on, and orders keep being confirmed
        $restriction = $this->billing->restriction($campaign->workspace_id);
        if ($restriction !== null) {
            throw Problem::make(402, 'billing-required', 'Choose a plan or pay the open invoice to send new campaigns.', ['reason' => $restriction]);
        }

        $category = $this->templates->check($campaign->number_id, CampaignTemplates::message($campaign));
        $purpose = CampaignTemplates::purpose($category);
        $count = $this->consents->audienceCount($purpose);

        if ($count === 0) {
            throw self::emptyAudience($purpose->value);
        }

        ['at' => $at, 'deferred' => $deferred] = $this->clock->startAt($purpose, $count, $scheduleAt);
        $this->ensureFitsDailyCap($count, $at);

        $campaign = DB::transaction(function () use ($campaignId, $at, $deferred, $category, $count, $actorId): Campaign {
            $campaign = $this->lifecycle->lock($campaignId) ?? throw Problem::notFound();
            if ($campaign->status !== CampaignStatus::Draft) {
                throw CampaignLifecycle::wrongState($campaign);
            }

            $this->lifecycle->move($campaign, CampaignStatus::Scheduled, 'scheduled', [
                'schedule_at' => $at,
                'deferred_for_quiet_hours' => $deferred,
                'scheduled_at' => now(),
                'template_category' => $category,
                'updated_by' => $actorId,
            ], $actorId, ['schedule_at' => $at->toIso8601String(), 'deferred_for_quiet_hours' => $deferred, 'audience_count' => $count]);

            if ($at->lessThanOrEqualTo(now())) {
                StartCampaignJob::dispatch($campaign->id)->afterCommit();
            }

            return $campaign;
        });

        return $campaign;
    }

    /**
     * The daily cap (#424) as WhatsApp will apply it at the start: a campaign bigger than the cap never fits; one
     * starting today must fit in what is left today (UTC).
     *
     * @throws Problem 403 broadcast-daily-cap
     */
    private function ensureFitsDailyCap(int $count, CarbonImmutable $at): void
    {
        ['cap' => $cap, 'used' => $used, 'remaining' => $remaining] = $this->stats->dailyUsage();
        $today = $at->utc()->isSameDay(CarbonImmutable::now('UTC'));

        if ($count > $cap || ($today && $count > $remaining)) {
            throw Problem::make(403, 'broadcast-daily-cap', $count > $cap
                ? "This campaign has {$count} recipients; this workspace can send {$cap} broadcast messages a day (UTC)."
                : "This campaign has {$count} recipients; this workspace can send {$cap} broadcast messages a day (UTC) and {$used} are queued or sent today. Schedule it for tomorrow.",
                ['cap' => $cap, 'used_today' => $used, 'audience_count' => $count]);
        }
    }

    public static function emptyAudience(string $purpose): Problem
    {
        return Problem::unprocessable('campaign-audience-empty', $purpose === 'marketing'
            ? 'No contact has opted in to marketing messages yet: import or record their consent first.'
            : 'No contact may receive this message.', ['purpose' => $purpose]);
    }
}
