<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use Illuminate\Support\Carbon;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Channels\Application\TrackedLinks;
use Modules\WhatsApp\Application\BroadcastCounts;
use Modules\WhatsApp\Application\BroadcastStats;

/** The API shape of a campaign, with its live counters once it has started (one query for a whole page). */
final class CampaignPresenter
{
    public function __construct(private readonly BroadcastStats $stats, private readonly TrackedLinks $links) {}

    /** @return array<string, mixed> */
    public function one(Campaign $campaign): array
    {
        return $this->many([$campaign])[0];
    }

    /**
     * @param  list<Campaign>  $campaigns
     * @return list<array<string, mixed>>
     */
    public function many(array $campaigns): array
    {
        $started = array_values(array_map(fn (Campaign $c): string => $c->id, array_filter($campaigns, fn (Campaign $c): bool => $c->started_at !== null)));
        $stats = $this->stats->many($started);
        $links = $this->links->forCampaigns(array_map(fn (Campaign $c): string => $c->id, $campaigns));

        return array_map(fn (Campaign $c): array => [...$this->present($c, $stats[$c->id] ?? null), 'tracked_links' => $links[$c->id] ?? []], $campaigns);
    }

    /** @return array<string, mixed> */
    private function present(Campaign $c, ?BroadcastCounts $stats): array
    {
        $at = fn (?Carbon $t): ?string => $t?->toIso8601String();

        return [
            'id' => $c->id,
            'name' => $c->name,
            'status' => $c->status->value,
            'number_id' => $c->number_id,
            'template' => [
                'name' => $c->template_name,
                'language' => $c->template_language,
                'category' => $c->template_category,
                'components' => array_values($c->template_components),
            ],
            'audience' => [
                'purpose' => CampaignTemplates::purpose($c->template_category)->value,
                'count' => $c->audience_count,
                'segment_id' => $c->segment_id,
            ],
            'schedule_at' => $at($c->schedule_at),
            'deferred_for_quiet_hours' => $c->deferred_for_quiet_hours,
            'deferred_for_daily_limit' => $c->deferred_for_daily_limit,
            // a campaign bigger than what was left of the daily broadcast limit sends in parts, one a day
            'parts' => $c->part === 0 ? null : [
                'current' => $c->part,
                'total' => max($c->part, (int) ($c->parts_estimated ?? $c->part)),
                'remaining_recipients' => $c->remaining_count,
                // frozen at the start, left out of a later part: opted out, blocked or deleted since (#554)
                'skipped_recipients' => $c->skipped_count,
                'next_at' => $at($c->next_part_at),
                'remaining_cancelled_at' => $at($c->remaining_cancelled_at),
            ],
            'failure' => $c->failure,
            'stats' => $stats?->toApi(),
            'scheduled_at' => $at($c->scheduled_at),
            'started_at' => $at($c->started_at),
            'completed_at' => $at($c->completed_at),
            'cancelled_at' => $at($c->cancelled_at),
            'failed_at' => $at($c->failed_at),
            'created_by' => $c->created_by,
            'created_at' => $at($c->created_at),
            'updated_at' => $at($c->updated_at),
        ];
    }
}
