<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\Jobs\ProcessStoreWebhooks;

/**
 * Every minute (owner connection, ids only, across workspaces):
 *  - wakes the drain job for workspaces whose store deliveries waited over a minute (a lost queue push
 *    or a Redis restart never strands a stored webhook);
 *  - once an hour, deletes processed deliveries older than the retention.
 */
final class SweepCommand extends Command
{
    protected $signature = 'commerce:sweep';

    protected $description = 'Recover stranded store webhooks and prune old ones';

    public function handle(TenantContext $context, Shards $shards): int
    {
        $woken = 0;
        $pruned = 0;
        foreach ($shards->shardOwners() as $connection) { // each shard's database (ADR 0015)
            $owner = DB::connection($connection);

            $workspaces = $owner->table('commerce_webhook_events')
                ->whereNull('processed_at')
                ->where('attempts', '<', ProcessStoreWebhooks::MAX_ATTEMPTS)
                ->where('created_at', '<', now()->subMinute())
                ->where('created_at', '>', now()->subDays(7))
                ->distinct()
                ->pluck('workspace_id');
            $woken += $workspaces->count();

            foreach ($workspaces as $workspaceId) {
                // A statement: PendingDispatch queues on destruction, which must happen inside the workspace.
                $context->run((string) $workspaceId, function () use ($workspaceId): void {
                    ProcessStoreWebhooks::dispatch((string) $workspaceId);
                });
            }

            if (now()->minute === 7) {
                $pruned += $owner->table('commerce_webhook_events')
                    ->whereNotNull('processed_at')
                    ->where('processed_at', '<', now()->subDays((int) config('commerce.webhook_retention_days', 30)))
                    ->limit(50000)
                    ->delete();
            }
        }

        $this->info("Woke {$woken} workspace(s); pruned {$pruned} delivery(ies).");

        return self::SUCCESS;
    }
}
