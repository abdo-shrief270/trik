<?php

declare(strict_types=1);

namespace Modules\Selling\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Modules\Selling\Application\Jobs\NotifyBackInStock;

/**
 * Every five minutes: the workspaces with back-in-stock alerts due (#199): a waiting alert whose product is active and
 * in stock (or untracked), or one past its date. Reads each shard on the owner connection (ids only, the partial index on
 * waiting alerts), then queues one NotifyBackInStock per workspace inside it. Suspended workspaces wait.
 */
final class StockAlertsCommand extends Command
{
    protected $signature = 'selling:stock-alerts {--limit=1000}';

    protected $description = 'Queue back-in-stock alerts that are due';

    public function handle(TenantContext $tenant, Shards $shards): int
    {
        $queued = 0;
        foreach ($shards->shardOwners() as $connection) {
            foreach (self::due(DB::connection($connection), max(1, (int) $this->option('limit'))) as $workspaceId) {
                $tenant->run($workspaceId, function () use ($workspaceId): void {
                    NotifyBackInStock::dispatch($workspaceId);
                });
                $queued++;
            }
        }
        $this->info("Queued back-in-stock alerts for {$queued} workspace(s).");

        return self::SUCCESS;
    }

    /**
     * The workspaces of one shard with alerts due (owner connection: ids only).
     *
     * @return list<string>
     */
    public static function due(ConnectionInterface $db, int $limit): array
    {
        return array_values(array_map(fn (\stdClass $r): string => (string) $r->workspace_id, $db->select(
            'select distinct a.workspace_id from selling_stock_alerts a'
            .' join workspaces w on w.id = a.workspace_id and w.suspended_at is null'
            .' join commerce_products p on p.id = a.product_id'
            ." where a.status = 'waiting' and (a.expires_at <= now() or (p.status = 'active' and (p.stock is null or p.stock > 0)))"
            .' limit ?',
            [$limit],
        )));
    }
}
