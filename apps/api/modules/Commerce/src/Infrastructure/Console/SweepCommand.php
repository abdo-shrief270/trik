<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\Jobs\DeliverStoreWebhooks;
use Modules\Commerce\Application\Jobs\ProcessStoreWebhooks;
use Modules\Commerce\Application\Jobs\RenewShopifyToken;

/**
 * Every minute (owner connection, ids only, across workspaces):
 *  - wakes the drain job for workspaces whose store deliveries waited over a minute (a lost queue push
 *    or a Redis restart never strands a stored webhook);
 *  - wakes the outbound webhook drain (#121) for workspaces with deliveries due (a retry's time came, or a lease ran out);
 *  - once an hour, renews the Shopify tokens of quiet stores before their refresh token ends (RenewShopifyToken);
 *  - once an hour, deletes processed deliveries older than the retention, and outbound delivery logs older than theirs.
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

            $outbound = $owner->table('commerce_webhook_deliveries')
                ->where('status', 'pending')->where('next_attempt_at', '<=', now())
                ->distinct()->limit(5000)->pluck('workspace_id');
            foreach ($outbound as $workspaceId) {
                $context->run((string) $workspaceId, function () use ($workspaceId): void {
                    DeliverStoreWebhooks::dispatch((string) $workspaceId);
                });
            }

            if (now()->minute === 7) {
                // Shopify stores nothing was sent to for a month: their refresh token must not run out
                $quiet = $owner->table('commerce_stores')->where('platform', 'shopify')->where('status', 'active')->whereNotNull('refresh_token')
                    ->where('refresh_expires_at', '<', now()->addDays(RenewShopifyToken::DAYS_LEFT))->limit(500)->get(['id', 'workspace_id']);
                foreach ($quiet as $store) {
                    $context->run((string) $store->workspace_id, function () use ($store): void {
                        RenewShopifyToken::dispatch((string) $store->workspace_id, (string) $store->id);
                    });
                }

                $pruned += $owner->table('commerce_webhook_deliveries')
                    ->where('created_at', '<', now()->subDays((int) config('commerce.outbound_webhooks.retention_days', 30)))
                    ->where('status', '!=', 'pending')
                    ->limit(50000)
                    ->delete();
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
