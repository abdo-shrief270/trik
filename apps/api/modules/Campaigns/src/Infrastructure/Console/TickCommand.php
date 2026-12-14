<?php

declare(strict_types=1);

namespace Modules\Campaigns\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Application\CampaignProgress;
use Modules\Campaigns\Application\Jobs\StartCampaignJob;

/**
 * Every minute, on every shard (ADR 0015): queues the start of due scheduled campaigns, and completes (or wakes) the
 * ones sending. Reads ids across workspaces on the owner connection through the partial indexes, then works inside
 * each workspace. Suspended workspaces (#423) are skipped: their campaigns wait. Two ticks at once (onOneServer and
 * withoutOverlapping aside) can't start a campaign twice: StartCampaign locks its row.
 */
final class TickCommand extends Command
{
    protected $signature = 'campaigns:tick {--limit=1000}';

    protected $description = 'Start due campaigns and complete the ones that finished sending';

    public function handle(TenantContext $tenant, Shards $shards, CampaignProgress $progress): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $queued = 0;
        $completed = 0;
        $resumed = 0;

        foreach ($shards->shardOwners() as $connection) {
            $db = DB::connection($connection);
            $due = $db->select(
                'select c.id, c.workspace_id from campaigns_campaigns c join workspaces w on w.id = c.workspace_id and w.suspended_at is null'
                ." where c.status = 'scheduled' and c.schedule_at <= ? order by c.schedule_at limit ?",
                [now(), $limit],
            );

            foreach ($due as $row) {
                // a statement, not an arrow function's value: the job must be queued inside the workspace
                $tenant->run((string) $row->workspace_id, function () use ($row): void {
                    StartCampaignJob::dispatch((string) $row->id);
                });
            }
            $queued += count($due);

            $sending = $db->select(
                'select c.id, c.workspace_id from campaigns_campaigns c join workspaces w on w.id = c.workspace_id and w.suspended_at is null'
                ." where c.status = 'sending' order by c.workspace_id limit ?",
                [$limit],
            );

            $byWorkspace = [];
            foreach ($sending as $row) {
                $byWorkspace[(string) $row->workspace_id][] = (string) $row->id;
            }
            foreach ($byWorkspace as $workspaceId => $ids) {
                $result = $tenant->run($workspaceId, fn (): array => $progress->check($ids));
                $completed += $result['completed'];
                $resumed += $result['resumed'];
            }
        }

        $this->info("Queued {$queued} start(s), completed {$completed}, resumed {$resumed}.");

        return self::SUCCESS;
    }
}
