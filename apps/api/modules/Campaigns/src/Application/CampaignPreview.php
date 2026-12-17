<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use Carbon\CarbonImmutable;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\WhatsApp\Application\BroadcastStats;

/**
 * What sending a campaign now would do, for the wizard's review step: who may receive it (one count query), the
 * effective daily broadcast limit and where it comes from, how the send would be split into parts (one a day) when it
 * is bigger than what is left today, how long today's part takes and when quiet hours would let it start, and what it would cost against
 * the month's message budget (#125). Reads only: no provider call (the template's category as last checked).
 */
final class CampaignPreview
{
    public function __construct(
        private readonly CampaignClock $clock,
        private readonly ContactConsents $consents,
        private readonly BroadcastStats $stats,
        private readonly CampaignCost $cost,
    ) {}

    /** @return array<string, mixed> */
    public function handle(string $campaignId): array
    {
        $campaign = Campaign::query()->findOrFail($campaignId);
        $purpose = CampaignTemplates::purpose($campaign->template_category);
        $count = $this->consents->audienceCount($purpose, segmentId: $campaign->segment_id);
        $usage = $this->stats->dailyUsage($campaign->number_id);
        $cap = $usage['cap'];
        $quiet = $this->clock->quietHours();
        ['at' => $at, 'deferred' => $deferred] = $this->clock->startAt($purpose, min($count, max(1, $cap)));
        $split = $cap > 0 ? $this->split($campaign->workspace_id, $purpose, $count, $cap, $usage['remaining'], $at, CarbonImmutable::parse($usage['resets_at'])) : null;
        $cost = $this->cost->estimate($campaign->workspace_id, $purpose, $campaign->segment_id);
        $budget = $cost['budget'];

        return [
            'campaign_id' => $campaign->id,
            'purpose' => $purpose->value,
            'audience_count' => $count,
            'estimated_seconds' => $this->clock->estimatedSeconds($split['first_part'] ?? $count),
            // the effective daily limit, where it comes from (override, plan, default, meta_tier), and today's use
            'daily_cap' => [...$usage, 'fits' => $split !== null && $split['parts'] === 1],
            'split' => $split,
            'quiet_hours' => [
                'applies' => $purpose === ConsentPurpose::Marketing && $quiet->enabled(),
                'start' => sprintf('%02d:%02d', intdiv($quiet->startMinute, 60), $quiet->startMinute % 60),
                'end' => sprintf('%02d:%02d', intdiv($quiet->endMinute, 60), $quiet->endMinute % 60),
                'timezone' => $quiet->zone->getName(),
            ],
            // when "send now" would start (later than now when quiet hours, or a used-up daily limit, hold it back)
            'starts_at' => ($split !== null ? CarbonImmutable::parse($split['first_part_at']) : $at)->toIso8601String(),
            'deferred_for_quiet_hours' => $deferred,
            // recipients by market at Meta's rate, less those inside a free entry point, and the budget after it
            'cost_estimate' => $cost,
            'problems' => array_values(array_filter([
                $count === 0 ? SendCampaign::emptyAudience($purpose->value)->problemCode : null,
                $cap > 0 ? null : 'broadcast-daily-cap',
                is_array($budget) && ($budget['hard_stop'] ?? false) === true ? 'message-budget-reached' : null,
            ])),
        ];
    }

    /**
     * How "send now" would be split into parts, one a day: today's part is what is left of today's limit (all of the
     * limit when it starts on a later day), each next part up to the full limit at the workspace's next midnight (the
     * end of quiet hours for marketing). An estimate: other campaigns and the consent re-check of later parts can change it.
     *
     * @return array{parts: int, first_part: int, per_day: int, last_part: int, first_part_at: string, next_part_at: string|null, last_part_at: string}
     */
    private function split(string $workspaceId, ConsentPurpose $purpose, int $count, int $cap, int $remaining, CarbonImmutable $at, CarbonImmutable $todayEnds): array
    {
        $today = $at->lessThan($todayEnds);
        $first = $today ? $remaining : $cap;
        if ($first <= 0) {
            // nothing left today: part 1 goes out tomorrow
            $at = $this->clock->nextDayStart($purpose, min($count, $cap), $workspaceId, $at);
            $first = $cap;
        }
        $first = min($count, $first);
        $rest = $count - $first;
        $parts = 1 + (int) ceil($rest / $cap);
        $last = $parts === 1 ? $first : $rest - ($parts - 2) * $cap;
        $next = $parts > 1 ? $this->clock->nextDayStart($purpose, min($rest, $cap), $workspaceId, $at) : null;
        $lastAt = $parts > 2 ? $this->clock->nextDayStart($purpose, $last, $workspaceId, $at->addDays($parts - 2)) : ($next ?? $at);

        return [
            'parts' => $parts,
            'first_part' => $first,
            'per_day' => $cap,
            'last_part' => $last,
            'first_part_at' => $at->toIso8601String(),
            'next_part_at' => $next?->toIso8601String(),
            'last_part_at' => $lastAt->toIso8601String(),
        ];
    }
}
