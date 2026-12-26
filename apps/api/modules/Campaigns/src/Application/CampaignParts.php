<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Http\Problem;
use App\Support\Queue\CampaignQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Domain\StartOutcome;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\MessageCosts\Application\BudgetGate;
use Modules\WhatsApp\Application\DailyBroadcastLimit;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;

/**
 * The next parts of a campaign sent in parts ("part 2 of 3"): when one is due (`next_part_at`, the workspace's next
 * midnight or the end of quiet hours for marketing), the tick queues ContinueCampaignJob, which runs this.
 *
 * - The template is checked again (Meta can pause it): the provider down → try again; refused → the remaining parts
 *   stop (`failure`), what was sent stays sent.
 * - Marketing in quiet hours (or running into them) → the part moves to when they end.
 * - Under the campaign's row lock and the workspace's broadcast lock: up to what is left today, the next recipients
 *   who may still receive it (consent re-checked: an opt-out since the start is skipped) are queued in WhatsApp and
 *   removed from the pending list, `part` + 1, and the next part is set for the next day. Nothing left today (another
 *   campaign used it): the part moves to the next day. Idempotent: a second run finds the part not due any more.
 * - A day's part bigger than `campaigns.start.queue_chunk` is queued a chunk per transaction (`part_filling`, due
 *   again at once): the broadcast lock is held for one chunk; the job works for `campaigns.start.budget_seconds`
 *   (less when others wait), then runs again (StartOutcome::Filling).
 * - The number disconnected, or the limit set to 0 in HQ → the remaining parts stop with the reason.
 */
final class CampaignParts
{
    public function __construct(
        private readonly CampaignTemplates $templates,
        private readonly CampaignLifecycle $lifecycle,
        private readonly CampaignClock $clock,
        private readonly CampaignRecipients $recipients,
        private readonly SendBroadcast $broadcasts,
        private readonly DailyBroadcastLimit $limits,
        private readonly BudgetGate $budget,
        private readonly CampaignQueue $queue,
    ) {}

    public function handle(string $campaignId): StartOutcome
    {
        $campaign = Campaign::query()->find($campaignId);
        if ($campaign === null || ! self::due($campaign)) {
            return StartOutcome::Skipped;
        }

        $message = CampaignTemplates::message($campaign);
        try {
            $category = $this->templates->check($campaign->number_id, $message);
        } catch (Problem $p) {
            if ($p->status >= 500) {
                return StartOutcome::Retry;
            }
            $this->stop($campaignId, $p->problemCode, (string) $p->detail);

            return StartOutcome::Failed;
        }
        $purpose = CampaignTemplates::purpose($category);

        // the message budget's hard stop (#136): the remaining parts of a marketing campaign stop at 100%
        $blocked = $purpose === ConsentPurpose::Marketing ? $this->budget->marketingBlocked($campaign->workspace_id) : null;
        if ($blocked !== null) {
            $this->stop($campaignId, 'message-budget-reached', (string) BudgetGate::problem($blocked)->detail);

            return StartOutcome::Failed;
        }

        if ($purpose === ConsentPurpose::Marketing) {
            ['at' => $at, 'deferred' => $deferred] = $this->clock->startAt($purpose, min($campaign->remaining_count, $this->limits->of($campaign->workspace_id)['limit']), CarbonImmutable::now());
            if ($deferred) {
                $this->moveNext($campaignId, $at, 'quiet_hours');

                return StartOutcome::Deferred;
            }
        }

        // a chunk per transaction (the broadcast lock held for one chunk), for up to the time budget, less when others wait
        // (CampaignQueue); then the job runs again (Filling). A crash between chunks leaves `part_filling` and `next_part_at` now: the tick resumes it.
        $budget = max(0.0, (float) config('campaigns.start.budget_seconds', 40));
        $started = hrtime(true);
        try {
            do {
                $outcome = $this->queueStep($campaignId, $message, $purpose);
            } while ($outcome === StartOutcome::Filling && ! $this->queue->turnOver($started, $budget));
        } catch (Problem $p) {
            $this->stop($campaignId, $p->problemCode, (string) $p->detail);

            return StartOutcome::Failed;
        }

        return $outcome;
    }

    /** Recipients queued per transaction while a day's part is queued (`campaigns.start.queue_chunk`). */
    public static function queueChunk(): int
    {
        return max(1, (int) config('campaigns.start.queue_chunk', 25_000));
    }

    /**
     * One transaction, under the campaign's row lock and the workspace's broadcast lock: up to a queue chunk of what is
     * left today. A new part starts (`part` + 1, audited) unless the current one is still filling. Started: the day's
     * part is queued; Filling: more of it is due now; Deferred: nothing left today.
     */
    private function queueStep(string $campaignId, TemplateMessage $message, ConsentPurpose $purpose): StartOutcome
    {
        return DB::transaction(function () use ($campaignId, $message, $purpose): StartOutcome {
            $campaign = $this->lifecycle->lock($campaignId);
            if ($campaign === null || ! self::due($campaign)) {
                return StartOutcome::Skipped;
            }
            $filling = $campaign->part_filling;
            $usage = $this->limits->reserve($campaign->workspace_id, $campaign->number_id);
            if ($usage['cap'] <= 0) {
                throw SendCampaign::neverFits($usage['cap']);
            }
            if ($usage['remaining'] <= 0) {
                $next = $this->clock->nextDayStart($purpose, min($campaign->remaining_count, $usage['cap']), $campaign->workspace_id);
                // a filling part ends here for today: what is left is the next part, tomorrow
                $campaign->forceFill(['next_part_at' => $next, 'part_filling' => false, 'parts_estimated' => $campaign->part + (int) ceil($campaign->remaining_count / $usage['cap'])])->save();
                $this->lifecycle->record($campaign, 'part_deferred', null, ['part' => $campaign->part + 1, 'next_part_at' => $next->toIso8601String(), 'reason' => 'daily_limit']);

                return StartOutcome::Deferred;
            }

            $progress = ['consumed' => 0, 'ordinal' => 0, 'skipped' => 0];
            $queued = $this->broadcasts->stream($campaign->number_id, $campaign->id, $message,
                $this->recipients->take($campaign->id, $purpose, min($usage['remaining'], self::queueChunk()), $progress));
            $this->recipients->forget($campaign->id, $progress['ordinal']);
            // no recipient row left while the count says there is: the rows are the truth. Without this a filling part would
            // run again at once, for ever, on an empty list
            $left = $progress['consumed'] === 0 ? 0 : max(0, $campaign->remaining_count - $progress['consumed']);
            $part = $filling ? $campaign->part : $campaign->part + 1;
            $todayLeft = max(0, $usage['remaining'] - $queued);
            $more = $left > 0 && $todayLeft > 0;

            $campaign->forceFill([
                'part' => $part,
                'remaining_count' => $left,
                'skipped_count' => $campaign->skipped_count + $progress['skipped'],
                'parts_estimated' => $part + (int) ceil(($more ? max(0, $left - $todayLeft) : $left) / $usage['cap']),
                'next_part_at' => $more ? now() : ($left > 0 ? $this->clock->nextDayStart($purpose, min($left, $usage['cap']), $campaign->workspace_id) : null),
                'part_filling' => $more,
                'updated_at' => now(),
            ])->save();
            $this->lifecycle->record($campaign, $filling ? 'part_continued' : 'part_started', null, ['part' => $part, 'queued' => $queued, 'skipped' => $progress['skipped'], 'remaining' => $left, 'limit' => $usage['cap']]);

            return $more ? StartOutcome::Filling : StartOutcome::Started;
        });
    }

    /** A part is due: sending, recipients left, its time has come. */
    public static function due(Campaign $campaign): bool
    {
        return $campaign->status === CampaignStatus::Sending && $campaign->remaining_count > 0
            && $campaign->next_part_at !== null && ! $campaign->next_part_at->isFuture();
    }

    /**
     * The remaining parts can't be sent (the template was refused, the number disconnected, the limit set to 0): they
     * stop, with the reason in `failure`; what was sent stays sent and the campaign completes once it has drained.
     */
    public function stop(string $campaignId, string $code, string $detail): void
    {
        DB::transaction(function () use ($campaignId, $code, $detail): void {
            $campaign = $this->lifecycle->lock($campaignId);
            if ($campaign === null || $campaign->status !== CampaignStatus::Sending || $campaign->remaining_count === 0) {
                return;
            }
            $dropped = $this->recipients->clear($campaign->id);
            $campaign->forceFill(['remaining_count' => 0, 'next_part_at' => null, 'part_filling' => false, 'parts_estimated' => $campaign->part,
                'failure' => ['code' => $code, 'detail' => $detail], 'updated_at' => now()])->save();
            $this->lifecycle->record($campaign, 'remaining_stopped', null, ['code' => $code, 'part' => $campaign->part, 'dropped' => $dropped]);
        });
    }

    private function moveNext(string $campaignId, CarbonImmutable $at, string $reason): void
    {
        DB::transaction(function () use ($campaignId, $at, $reason): void {
            $campaign = $this->lifecycle->lock($campaignId);
            if ($campaign !== null && self::due($campaign)) {
                $campaign->forceFill(['next_part_at' => $at, 'updated_at' => now()])->save();
                $this->lifecycle->record($campaign, 'part_deferred', null, ['part' => $campaign->part + 1, 'next_part_at' => $at->toIso8601String(), 'reason' => $reason]);
            }
        });
    }
}
