<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use Modules\Campaigns\Application\Jobs\StartCampaignJob;
use Modules\Campaigns\Domain\CampaignStatus;
use Modules\Campaigns\Infrastructure\Models\Campaign;

/**
 * The scheduler's work for one workspace (TickCommand finds the workspaces on every shard and runs this inside each):
 * queue the start of due campaigns, then complete, wake or continue (the next part) the ones sending (CampaignProgress).
 */
final class CampaignTick
{
    public function __construct(private readonly CampaignProgress $progress) {}

    /**
     * @param  list<string>|null  $due  ids already found (the tick's cross-shard read); null: look in this workspace
     * @param  list<string>|null  $sending  likewise
     * @return array{queued: int, completed: int, resumed: int, continued: int}
     */
    public function run(?array $due = null, ?array $sending = null): array
    {
        $due ??= array_values(Campaign::query()->where('status', CampaignStatus::Scheduled)->where('schedule_at', '<=', now())->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
        $sending ??= array_values(Campaign::query()->where('status', CampaignStatus::Sending)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());

        foreach ($due as $id) {
            StartCampaignJob::dispatch($id);
        }

        return ['queued' => count($due), ...($sending === [] ? ['completed' => 0, 'resumed' => 0, 'continued' => 0] : $this->progress->check($sending))];
    }
}
