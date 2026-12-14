<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use Carbon\CarbonImmutable;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\WhatsApp\Application\BroadcastStats;

/**
 * What sending a campaign now would do, for the wizard's review step: who may receive it (one count query), the daily
 * cap, how long it takes and when quiet hours would let it start. Reads only: no provider call (the template's category
 * as last checked).
 */
final class CampaignPreview
{
    public function __construct(
        private readonly CampaignClock $clock,
        private readonly ContactConsents $consents,
        private readonly BroadcastStats $stats,
    ) {}

    /** @return array<string, mixed> */
    public function handle(string $campaignId): array
    {
        $campaign = Campaign::query()->findOrFail($campaignId);
        $purpose = CampaignTemplates::purpose($campaign->template_category);
        $count = $this->consents->audienceCount($purpose);
        $usage = $this->stats->dailyUsage();
        $quiet = $this->clock->quietHours();
        ['at' => $at, 'deferred' => $deferred] = $this->clock->startAt($purpose, $count);
        $fits = $count <= $usage['cap'] && (! $at->isSameDay(CarbonImmutable::now('UTC')) || $count <= $usage['remaining']);

        return [
            'campaign_id' => $campaign->id,
            'purpose' => $purpose->value,
            'audience_count' => $count,
            'estimated_seconds' => $this->clock->estimatedSeconds($count),
            'daily_cap' => [...$usage, 'fits' => $fits],
            'quiet_hours' => [
                'applies' => $purpose === ConsentPurpose::Marketing && $quiet->enabled(),
                'start' => sprintf('%02d:%02d', intdiv($quiet->startMinute, 60), $quiet->startMinute % 60),
                'end' => sprintf('%02d:%02d', intdiv($quiet->endMinute, 60), $quiet->endMinute % 60),
                'timezone' => $quiet->zone->getName(),
            ],
            // when "send now" would start (later than now when quiet hours hold it back)
            'starts_at' => $at->toIso8601String(),
            'deferred_for_quiet_hours' => $deferred,
            'problems' => array_values(array_filter([
                $count === 0 ? SendCampaign::emptyAudience($purpose->value)->problemCode : null,
                $fits ? null : 'broadcast-daily-cap',
            ])),
        ];
    }
}
