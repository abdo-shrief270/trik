<?php

declare(strict_types=1);

namespace Modules\Selling\Infrastructure\Console;

use App\Support\Commerce\InStockProducts;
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
     * The workspaces of one shard with alerts due (owner connection: ids only): an alert past its date, or one whose
     * product is back in stock (asked through Commerce's InStockProducts: Selling never reads its table).
     *
     * @return list<string>
     */
    public static function due(ConnectionInterface $db, int $limit): array
    {
        $ids = fn (array $rows, string $column): array => array_values(array_map(fn (\stdClass $r): string => (string) $r->{$column}, $rows));
        $expired = $ids($db->select(
            'select distinct a.workspace_id from selling_stock_alerts a join workspaces w on w.id = a.workspace_id and w.suspended_at is null'
            ." where a.status = 'waiting' and a.expires_at <= now() limit ?",
            [$limit],
        ), 'workspace_id');
        $products = $ids($db->select(
            'select distinct a.product_id from selling_stock_alerts a join workspaces w on w.id = a.workspace_id and w.suspended_at is null'
            ." where a.status = 'waiting'",
        ), 'product_id');
        $back = $products === [] ? [] : app(InStockProducts::class)->inStockOn($db, $products);
        $ready = $back === [] ? [] : $ids($db->select(
            'select distinct a.workspace_id from selling_stock_alerts a join workspaces w on w.id = a.workspace_id and w.suspended_at is null'
            ." where a.status = 'waiting' and a.product_id = any(?::uuid[]) limit ?",
            ['{'.implode(',', $back).'}', $limit],
        ), 'workspace_id');

        return array_slice(array_values(array_unique([...$expired, ...$ready])), 0, $limit);
    }
}
