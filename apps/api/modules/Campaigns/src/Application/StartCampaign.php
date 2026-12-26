<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Http\Problem;
use App\Support\Queue\CampaignQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Application\Jobs\ContinueCampaignJob;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Domain\StartOutcome;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\MessageCosts\Application\BudgetGate;
use Modules\WhatsApp\Application\DailyBroadcastLimit;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;

/**
 * Starts a due campaign: freezes its audience and queues it in WhatsApp (SendBroadcast::stream).
 *
 * The audience is frozen by being queued: one transaction locks the campaign's row, streams the contacts
 * ContactConsents::audience() allows at that moment (1,000 per query, flat memory) into WhatsApp's broadcast sends, and
 * moves the campaign to "sending". Those rows are the snapshot, so no second copy of the audience is written and read
 * back; a crash or a refusal rolls everything back and nothing is half-queued. Consent is not checked again per
 * message: the window is the send itself (100,000 contacts take about 21 minutes at 80 a second), a contact who replies
 * STOP has already received this campaign's one message, and every later campaign leaves them out.
 *
 * **The daily broadcast limit** (DailyBroadcastLimit: the override, the plan's limit or the default, in the workspace's
 * day): the start takes the workspace's broadcast lock and queues only what is left today (part 1); the rest of the
 * audience is kept in order (CampaignRecipients) and goes out the next day(s), one part a day (CampaignParts), each part
 * re-checked against consent. Nothing left today: the start moves to tomorrow. A limit of 0 (nothing can ever be sent)
 * fails the campaign with `broadcast-daily-cap`.
 *
 * Two starts can't both run: the row lock and the state check inside it (a second tick, a retried job, the "send"
 * request's job and the tick at once). Everything that can refuse a start is checked before the lock (the template at
 * the provider, quiet hours) and ends as "failed" with the reason, never stuck in "scheduled" or "sending".
 */
final class StartCampaign
{
    public function __construct(
        private readonly CampaignTemplates $templates,
        private readonly CampaignLifecycle $lifecycle,
        private readonly CampaignClock $clock,
        private readonly ContactConsents $consents,
        private readonly SendBroadcast $broadcasts,
        private readonly DailyBroadcastLimit $limits,
        private readonly CampaignRecipients $recipients,
        private readonly BudgetGate $budget,
        private readonly CampaignQueue $queue,
    ) {}

    public function handle(string $campaignId): StartOutcome
    {
        $campaign = Campaign::query()->find($campaignId);
        if ($campaign === null || $campaign->status !== CampaignStatus::Scheduled || $campaign->schedule_at?->isFuture() !== false) {
            return StartOutcome::Skipped;
        }

        $message = CampaignTemplates::message($campaign);
        try {
            $category = $this->templates->check($campaign->number_id, $message);
        } catch (Problem $p) {
            if ($p->status >= 500) {
                return StartOutcome::Retry; // the provider couldn't answer: try again shortly
            }
            $this->lifecycle->fail($campaignId, $p->problemCode, (string) $p->detail);

            return StartOutcome::Failed;
        }

        $purpose = CampaignTemplates::purpose($category);
        $count = $this->consents->audienceCount($purpose, segmentId: $campaign->segment_id);
        if ($count === 0) {
            $this->lifecycle->fail($campaignId, 'campaign-audience-empty', (string) SendCampaign::emptyAudience($purpose->value)->detail);

            return StartOutcome::Failed;
        }

        // the message budget's hard stop (#136): a marketing campaign doesn't start once the month's budget is spent
        $blocked = $purpose === ConsentPurpose::Marketing ? $this->budget->marketingBlocked($campaign->workspace_id) : null;
        if ($blocked !== null) {
            $this->lifecycle->fail($campaignId, 'message-budget-reached', (string) BudgetGate::problem($blocked)->detail);

            return StartOutcome::Failed;
        }

        if ($purpose === ConsentPurpose::Marketing && $this->deferred($campaignId, $count)) {
            return StartOutcome::Deferred;
        }

        // the audience fits in what is left today (checked unlocked, again under the lock): one transaction, as ever.
        // Bigger: written in steps first, then today's part from what was written (#554)
        // A big one (over `campaigns.start.single_max`) too: one transaction never writes more than a chunk.
        $usage = $this->limits->usage($campaign->workspace_id, $campaign->number_id);
        $singleMax = max(1, (int) config('campaigns.start.single_max', 25_000));
        if ($campaign->prepare_state !== null || ($usage['remaining'] > 0 && ($count > $usage['remaining'] || $count > $singleMax))) {
            return $this->inSteps($campaignId, $message, $purpose, $category);
        }

        try {
            $outcome = DB::transaction(function () use ($campaignId, $message, $purpose, $category, $count): StartOutcome {
                $campaign = $this->lifecycle->lock($campaignId);
                if ($campaign === null || $campaign->status !== CampaignStatus::Scheduled || $campaign->schedule_at?->isFuture() !== false) {
                    return StartOutcome::Skipped; // started, cancelled or moved meanwhile
                }
                if ($campaign->prepare_state !== null) {
                    // another run (a second job once the unique lock lapsed) began writing in steps meanwhile: go on
                    // that way, never queue the audience twice beside its rows
                    return StartOutcome::Preparing;
                }

                // the workspace's broadcast lock until this commits: what is left today can't shrink under us
                $usage = $this->limits->reserve($campaign->workspace_id, $campaign->number_id);
                if ($usage['cap'] <= 0) {
                    throw SendCampaign::neverFits($usage['cap']);
                }
                if ($usage['remaining'] <= 0) {
                    // nothing left today: the whole campaign starts tomorrow (part 1 then)
                    $at = $this->clock->nextDayStart($purpose, min($count, $usage['cap']), $campaign->workspace_id);
                    $this->lifecycle->move($campaign, CampaignStatus::Scheduled, 'deferred', ['schedule_at' => $at, 'deferred_for_daily_limit' => true],
                        audit: ['schedule_at' => $at->toIso8601String(), 'reason' => 'daily_limit', 'used_today' => $usage['used'], 'limit' => $usage['cap']]);

                    return StartOutcome::Deferred;
                }

                // today's part goes to WhatsApp now; the rest is kept, in order, for the next days' parts
                $split = new AudienceSplit($this->consents->audience($purpose, segmentId: $campaign->segment_id), $usage['remaining']);
                $queued = $this->broadcasts->stream($campaign->number_id, $campaign->id, $message, $split->head());
                $rest = $this->recipients->store($campaign->workspace_id, $campaign->id, $split->rest());
                if ($queued === 0) {
                    throw SendCampaign::emptyAudience($purpose->value);
                }

                $this->lifecycle->move($campaign, CampaignStatus::Sending, 'started', [
                    'started_at' => now(),
                    'audience_count' => $queued + $rest,
                    'template_category' => $category,
                    'part' => 1,
                    'remaining_count' => $rest,
                    'parts_estimated' => 1 + (int) ceil($rest / $usage['cap']),
                    'next_part_at' => $rest > 0 ? $this->clock->nextDayStart($purpose, min($rest, $usage['cap']), $campaign->workspace_id) : null,
                ], audit: ['audience_count' => $queued + $rest, 'part' => 1, 'queued' => $queued, 'remaining' => $rest, 'limit' => $usage['cap'], 'limit_source' => $usage['source']]);

                return StartOutcome::Started;
            });
        } catch (Problem $p) {
            $this->lifecycle->fail($campaignId, $p->problemCode, (string) $p->detail);

            return StartOutcome::Failed;
        }

        return $outcome;
    }

    /**
     * The start in steps (#554). A big audience written in one transaction held the workspace's broadcast lock (every
     * other campaign and part of the workspace waited) and the campaign's row for minutes, and a failure near the end
     * threw all of it away. Instead:
     *
     * 1. prepare(): the audience is written to campaigns_pending_recipients a chunk per transaction, outside the
     *    broadcast lock, with the cursor in `prepare_state`. The campaign stays "scheduled" meanwhile, and only a
     *    "sending" campaign's rows are ever taken (CampaignParts), so a half-written audience is never sent; a crash
     *    resumes from the cursor; a preparation older than `campaigns.start.prepare_minutes` starts over (the audience
     *    is frozen when the start happens, not hours before). Each job run works for at most
     *    `campaigns.start.budget_seconds`, less when others wait (CampaignQueue), then the job runs again (StartOutcome::Preparing).
     * 2. One short transaction, under the row lock and the broadcast lock: today's part (at most
     *    `campaigns.start.queue_chunk` of it) is taken from the written rows (consent re-checked, as a later part does)
     *    and queued in WhatsApp, and the campaign moves to "sending" with the rest as its next parts. More of today's
     *    part left: `part_filling`, and ContinueCampaignJob queues it a chunk per transaction (CampaignParts). Nothing
     *    left today: the start moves to tomorrow and the rows written are dropped.
     *
     * All or nothing as before: the campaign sends nothing until step 2 commits, and a cancel or a failure drops the rows.
     */
    private function inSteps(string $campaignId, TemplateMessage $message, ConsentPurpose $purpose, string $category): StartOutcome
    {
        $prepared = $this->prepare($campaignId, $purpose);
        if ($prepared !== StartOutcome::Started) {
            return $prepared;
        }

        $filling = false;
        try {
            $outcome = DB::transaction(function () use ($campaignId, $message, $purpose, $category, &$filling): StartOutcome {
                $campaign = $this->lifecycle->lock($campaignId);
                $state = $campaign?->prepare_state;
                if ($campaign === null || ! self::due($campaign) || $state === null || ! $state['done'] || $state['purpose'] !== $purpose->value) {
                    return StartOutcome::Skipped;
                }
                $count = $state['count'];
                $usage = $this->limits->reserve($campaign->workspace_id, $campaign->number_id);
                if ($usage['cap'] <= 0) {
                    throw SendCampaign::neverFits($usage['cap']);
                }
                if ($usage['remaining'] <= 0) {
                    return StartOutcome::Deferred; // moved to tomorrow below, once the broadcast lock is let go
                }

                // today's part, at most a queue chunk in this transaction: the rest of it follows a chunk per
                // transaction (part_filling, CampaignParts), so the broadcast lock is never held for a whole big part
                $progress = ['consumed' => 0, 'ordinal' => 0, 'skipped' => 0];
                $queued = $this->broadcasts->stream($campaign->number_id, $campaign->id, $message,
                    $this->recipients->take($campaign->id, $purpose, min($usage['remaining'], CampaignParts::queueChunk()), $progress));
                $this->recipients->forget($campaign->id, $progress['ordinal']);
                $rest = max(0, $count - $progress['consumed']);
                if ($queued === 0) {
                    throw SendCampaign::emptyAudience($purpose->value);
                }
                $todayLeft = max(0, $usage['remaining'] - $queued);
                $filling = $rest > 0 && $todayLeft > 0;

                $this->lifecycle->move($campaign, CampaignStatus::Sending, 'started', [
                    'started_at' => now(),
                    'audience_count' => $count - $progress['skipped'],
                    'template_category' => $category,
                    'part' => 1,
                    'remaining_count' => $rest,
                    'skipped_count' => $progress['skipped'],
                    'parts_estimated' => 1 + (int) ceil(($filling ? max(0, $rest - $todayLeft) : $rest) / $usage['cap']),
                    'next_part_at' => $filling ? now() : ($rest > 0 ? $this->clock->nextDayStart($purpose, min($rest, $usage['cap']), $campaign->workspace_id) : null),
                    'part_filling' => $filling,
                    'prepare_state' => null,
                ], audit: ['audience_count' => $count - $progress['skipped'], 'part' => 1, 'queued' => $queued, 'remaining' => $rest,
                    'limit' => $usage['cap'], 'limit_source' => $usage['source'], 'prepared_in_steps' => true]);

                return StartOutcome::Started;
            });
        } catch (Problem $p) {
            $this->lifecycle->fail($campaignId, $p->problemCode, (string) $p->detail);

            return StartOutcome::Failed;
        }

        if ($outcome === StartOutcome::Deferred) {
            $this->deferWritten($campaignId, $purpose);
        }
        if ($filling) {
            ContinueCampaignJob::dispatch($campaignId); // the rest of today's part, a chunk per transaction, at once
        }

        return $outcome;
    }

    /**
     * Step 1: writes the audience a chunk per transaction (each under the campaign's row lock: two runs take turns,
     * and a cancel waits for at most one chunk). Started: all written; Preparing: the time budget ran out, run again;
     * Skipped: started, cancelled or moved meanwhile.
     */
    private function prepare(string $campaignId, ConsentPurpose $purpose): StartOutcome
    {
        $chunk = max(1, (int) config('campaigns.start.chunk', 5_000));
        $budget = max(0.0, (float) config('campaigns.start.budget_seconds', 40));
        $fresh = max(1, (int) config('campaigns.start.prepare_minutes', 60));
        $started = hrtime(true);

        while (true) {
            $step = DB::transaction(function () use ($campaignId, $purpose, $chunk, $fresh): ?StartOutcome {
                $campaign = $this->lifecycle->lock($campaignId);
                if ($campaign === null || ! self::due($campaign)) {
                    return StartOutcome::Skipped;
                }
                $state = $campaign->prepare_state;
                $stale = $state !== null && ($state['purpose'] !== $purpose->value || ! isset($state['at'])
                    || CarbonImmutable::parse((string) $state['at'])->addMinutes($fresh)->isPast());
                if ($state === null || $stale) {
                    $this->recipients->clear($campaign->id); // a stale or interrupted earlier start's rows
                    $state = ['purpose' => $purpose->value, 'after' => null, 'count' => 0, 'done' => false, 'at' => now()->toIso8601String()];
                }
                if ($state['done']) {
                    return StartOutcome::Started;
                }

                $page = $this->consents->audiencePage($purpose, $state['after'], $chunk, segmentId: $campaign->segment_id);
                $state['count'] += $this->recipients->store($campaign->workspace_id, $campaign->id, [$page['members']], $state['count']);
                $state['after'] = $page['next'];
                $state['done'] = $page['next'] === null;
                $campaign->forceFill(['prepare_state' => $state, 'updated_at' => now()])->save();

                return $state['done'] ? StartOutcome::Started : null;
            });
            if ($step !== null) {
                return $step;
            }
            if ($this->queue->turnOver($started, $budget)) {
                return StartOutcome::Preparing;
            }
        }
    }

    /** Nothing left today: the start moves to tomorrow, and what was written is dropped (written again then). */
    private function deferWritten(string $campaignId, ConsentPurpose $purpose): void
    {
        DB::transaction(function () use ($campaignId, $purpose): void {
            $campaign = $this->lifecycle->lock($campaignId);
            if ($campaign === null || $campaign->status !== CampaignStatus::Scheduled || $campaign->prepare_state === null) {
                return;
            }
            $usage = $this->limits->usage($campaign->workspace_id, $campaign->number_id);
            $count = $campaign->prepare_state['count'];
            $this->recipients->clear($campaign->id);
            $at = $this->clock->nextDayStart($purpose, min($count, max(1, $usage['cap'])), $campaign->workspace_id);
            $this->lifecycle->move($campaign, CampaignStatus::Scheduled, 'deferred', ['schedule_at' => $at, 'deferred_for_daily_limit' => true, 'prepare_state' => null],
                audit: ['schedule_at' => $at->toIso8601String(), 'reason' => 'daily_limit', 'used_today' => $usage['used'], 'limit' => $usage['cap']]);
        });
    }

    private static function due(Campaign $campaign): bool
    {
        return $campaign->status === CampaignStatus::Scheduled && $campaign->schedule_at?->isFuture() === false;
    }

    /** Quiet hours came (or the send would run into them): moves the start to when they end. */
    private function deferred(string $campaignId, int $count): bool
    {
        ['at' => $at, 'deferred' => $deferred] = $this->clock->startAt(ConsentPurpose::Marketing, $count, CarbonImmutable::now());

        if (! $deferred) {
            return false;
        }

        DB::transaction(function () use ($campaignId, $at): void {
            $campaign = $this->lifecycle->lock($campaignId);
            if ($campaign !== null && $campaign->status === CampaignStatus::Scheduled) {
                $this->lifecycle->move($campaign, CampaignStatus::Scheduled, 'deferred', ['schedule_at' => $at, 'deferred_for_quiet_hours' => true], audit: ['schedule_at' => $at->toIso8601String()]);
            }
        });

        return true;
    }
}
