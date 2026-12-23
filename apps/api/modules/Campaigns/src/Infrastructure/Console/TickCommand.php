<?php

declare(strict_types=1);

namespace Modules\Campaigns\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Application\CampaignTick;

/**
 * Every minute, on every shard (ADR 0015): queues the start of due scheduled campaigns, and completes (or wakes) the
 * ones sending. Reads ids across workspaces on the owner connection through the partial indexes, then works inside
 * each workspace. `--limit` campaigns per shard, taken in turns across workspaces (round-robin, the workspace order
 * rotating every minute): one busy workspace can't starve the others. Suspended workspaces (#423) are skipped: their
 * campaigns wait. Two ticks at once (onOneServer and
 * withoutOverlapping aside) can't start a campaign twice: StartCampaign locks its row.
 */
final class TickCommand extends Command
{
    protected $signature = 'campaigns:tick {--limit=1000}';

    protected $description = 'Start due campaigns and complete the ones that finished sending';

    public function handle(TenantContext $tenant, Shards $shards, CampaignTick $tick): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $totals = ['queued' => 0, 'completed' => 0, 'resumed' => 0, 'continued' => 0];

        foreach ($shards->shardOwners() as $connection) {
            // fair: round-robin across workspaces (each one's first campaign, then each one's second…), the workspaces in an
            // order that turns every minute, so one workspace with thousands of campaigns can't keep later ones out of
            // the limit, and the same workspaces don't always lose at its edge
            $rows = DB::connection($connection)->select(<<<'SQL'
                select id, workspace_id, status from (
                    select c.id, c.workspace_id, c.status,
                           row_number() over (partition by c.workspace_id order by c.status desc, c.schedule_at nulls first, c.id) as turn
                      from campaigns_campaigns c
                      join workspaces w on w.id = c.workspace_id and w.suspended_at is null
                     where (c.status = 'scheduled' and c.schedule_at <= ?) or c.status = 'sending'
                ) t
                order by turn, md5(workspace_id::text || ?), id
                limit ?
                SQL, [now(), now()->format('YmdHi'), $limit]);

            $byWorkspace = [];
            foreach ($rows as $row) {
                $byWorkspace[(string) $row->workspace_id][(string) $row->status][] = (string) $row->id;
            }

            foreach ($byWorkspace as $workspaceId => $ids) {
                // a statement, not an arrow function's value: start jobs must be queued inside the workspace
                $tenant->run($workspaceId, function () use ($tick, $ids, &$totals): void {
                    foreach ($tick->run($ids['scheduled'] ?? [], $ids['sending'] ?? []) as $key => $n) {
                        $totals[$key] += $n;
                    }
                });
            }
        }

        $this->info("Queued {$totals['queued']} start(s), completed {$totals['completed']}, resumed {$totals['resumed']}, continued {$totals['continued']}.");

        return self::SUCCESS;
    }
}
