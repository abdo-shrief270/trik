<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Domain\StartOutcome;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\WhatsApp\Application\SendBroadcast;

/**
 * Starts a due campaign: freezes its audience and queues it in WhatsApp (SendBroadcast::stream).
 *
 * The audience is frozen by being queued: one transaction locks the campaign's row, streams the contacts
 * ContactConsents::audience() allows at that moment (1,000 per query, flat memory) into WhatsApp's broadcast sends, and
 * moves the campaign to "sending". Those rows are the snapshot, so no second copy of the audience is written and read
 * back; a crash or a refusal (the daily cap) rolls everything back and nothing is half-queued. Consent is not checked
 * again per message: the window is the send itself (100,000 contacts take about 21 minutes at 80 a second), a contact
 * who replies STOP has already received this campaign's one message, and every later campaign leaves them out.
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
        $count = $this->consents->audienceCount($purpose);
        if ($count === 0) {
            $this->lifecycle->fail($campaignId, 'campaign-audience-empty', (string) SendCampaign::emptyAudience($purpose->value)->detail);

            return StartOutcome::Failed;
        }

        if ($purpose === ConsentPurpose::Marketing && $this->deferred($campaignId, $count)) {
            return StartOutcome::Deferred;
        }

        try {
            $started = DB::transaction(function () use ($campaignId, $message, $purpose, $category, $count): bool {
                $campaign = $this->lifecycle->lock($campaignId);
                if ($campaign === null || $campaign->status !== CampaignStatus::Scheduled || $campaign->schedule_at?->isFuture() !== false) {
                    return false; // started, cancelled or moved meanwhile
                }

                $queued = $this->broadcasts->stream($campaign->number_id, $campaign->id, $message, self::phones($this->consents->audience($purpose)), $count);
                if ($queued === 0) {
                    throw SendCampaign::emptyAudience($purpose->value);
                }

                $this->lifecycle->move($campaign, CampaignStatus::Sending, 'started', [
                    'started_at' => now(),
                    'audience_count' => $queued,
                    'template_category' => $category,
                ], audit: ['audience_count' => $queued]);

                return true;
            });
        } catch (Problem $p) {
            $this->lifecycle->fail($campaignId, $p->problemCode, (string) $p->detail);

            return StartOutcome::Failed;
        }

        return $started ? StartOutcome::Started : StartOutcome::Skipped;
    }

    /**
     * The audience's phones, chunk by chunk (still one query per chunk, read when asked for).
     *
     * @param  Generator<int, list<array{contact_id: string, phone: string}>>  $audience
     * @return Generator<int, list<string>>
     */
    private static function phones(Generator $audience): Generator
    {
        foreach ($audience as $chunk) {
            yield array_column($chunk, 'phone');
        }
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
