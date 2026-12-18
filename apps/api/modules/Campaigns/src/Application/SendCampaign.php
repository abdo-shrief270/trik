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
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\MessageCosts\Application\BudgetGate;
use Modules\WhatsApp\Application\BroadcastStats;

/**
 * "Send" on a draft: checks everything that can be checked now and refuses with a problem (the campaign stays a
 * draft), then schedules it, now or at `schedule_at`, moved out of quiet hours for marketing. The start itself is a
 * job (StartCampaignJob): the audience is frozen and queued there, never inside the request. A campaign bigger than
 * what is left of today's broadcast limit is accepted: it sends in parts, one a day (StartCampaign, CampaignParts).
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
        private readonly BudgetGate $budget,
        private readonly CampaignCost $cost,
    ) {}

    /**
     * @throws Problem 402 billing-required (the trial ended without a plan, an invoice is unpaid past the grace period,
     *                 or the subscription was cancelled: #150, #149); 409 campaign-state (not a draft) / number-disconnected; 422 template-not-approved,
     *                 template-category-not-allowed, campaign-audience-empty; 403 broadcast-daily-cap (the daily limit
     *                 is 0: bigger than what is left today is fine, the rest continues tomorrow);
     *                 403 message-budget-reached (marketing, the budget's hard stop: the month's spend plus this
     *                 campaign's estimate would pass the budget, #136); 503 templates-unavailable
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
        $count = $this->consents->audienceCount($purpose, segmentId: $campaign->segment_id);

        if ($count === 0) {
            throw self::emptyAudience($purpose->value);
        }

        ['at' => $at, 'deferred' => $deferred] = $this->clock->startAt($purpose, $count, $scheduleAt);
        // over what is left today is fine (the rest continues tomorrow, in parts); only a limit of 0 can never send
        $limit = $this->stats->dailyUsage($campaign->number_id);
        if ($limit['cap'] <= 0) {
            throw self::neverFits($limit['cap']);
        }
        // the message budget's hard stop (#136): only priced when the workspace turned it on
        if ($purpose === ConsentPurpose::Marketing && $this->budget->hardStop($campaign->workspace_id)) {
            $this->budget->assertMarketingAllowed($campaign->workspace_id, (int) $this->cost->estimate($campaign->workspace_id, $purpose, $campaign->segment_id)['cost_micros']);
        }

        $campaign = DB::transaction(function () use ($campaignId, $at, $deferred, $category, $count, $actorId, $limit): Campaign {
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
            ], $actorId, ['schedule_at' => $at->toIso8601String(), 'deferred_for_quiet_hours' => $deferred, 'audience_count' => $count, 'daily_limit' => $limit['cap']]);

            if ($at->lessThanOrEqualTo(now())) {
                StartCampaignJob::dispatch($campaign->id)->afterCommit();
            }

            return $campaign;
        });

        return $campaign;
    }

    /**
     * The one refusal left for the daily broadcast limit: a limit of 0 (turned off for this workspace in HQ), so no part
     * can ever be sent. A campaign bigger than what is left today is not refused: it continues tomorrow, in parts.
     */
    public static function neverFits(int $limit): Problem
    {
        return Problem::make(403, 'broadcast-daily-cap', "This workspace can send {$limit} broadcast messages a day: no campaign can be sent. Ask Trik's team.", ['cap' => $limit]);
    }

    public static function emptyAudience(string $purpose): Problem
    {
        return Problem::unprocessable('campaign-audience-empty', $purpose === 'marketing'
            ? 'No contact has opted in to marketing messages yet: import or record their consent first.'
            : 'No contact may receive this message.', ['purpose' => $purpose]);
    }
}
