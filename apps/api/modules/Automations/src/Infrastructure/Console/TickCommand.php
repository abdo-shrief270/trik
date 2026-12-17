<?php

declare(strict_types=1);

namespace Modules\Automations\Infrastructure\Console;

use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Automations\Application\AutomationTick;

/**
 * Every minute, on every shard (ADR 0015): wakes runs whose wait is over (and runs a dead worker left `running`), at
 * most `automations.tick_limit` per shard (the rest the next minute; AdvanceRun is unique per run while queued), and
 * runs the scheduled triggers (abandoned carts, customers without an order) of active automations. Suspended
 * workspaces wait. `--prune` (daily): finished runs older than `automations.keep_days` are deleted.
 */
final class TickCommand extends Command
{
    protected $signature = 'automations:tick {--prune}';

    protected $description = 'Wake automation runs whose wait is over and run the scheduled triggers';

    public function handle(Shards $shards, AutomationTick $tick): int
    {
        if ($this->option('prune')) {
            $deleted = 0;
            foreach ($shards->shardOwners() as $connection) {
                $deleted += $tick->prune(DB::connection($connection));
            }
            $this->info("Deleted {$deleted} finished run(s).");

            return self::SUCCESS;
        }

        $limit = max(1, (int) config('automations.tick_limit', 2000));
        $woken = 0;
        $started = 0;
        foreach ($shards->shardOwners() as $connection) {
            $db = DB::connection($connection);
            foreach ($tick->dueRuns($db, $limit) as $workspaceId => $ids) {
                $woken += $tick->wake($workspaceId, $ids);
            }
            foreach ($tick->scheduledAutomations($db) as $workspaceId => $ids) {
                $started += $tick->runScheduled($workspaceId, $ids);
            }
        }
        $this->info("Woke {$woken} run(s), started {$started} from scheduled triggers.");

        return self::SUCCESS;
    }
}
