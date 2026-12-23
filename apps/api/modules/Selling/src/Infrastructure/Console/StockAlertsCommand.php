<?php

declare(strict_types=1);

namespace Modules\Selling\Infrastructure\Console;

use App\Support\Commerce\InStockProducts;
use App\Support\Sharding\Catalog;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Selling\Application\Jobs\NotifyBackInStock;
use Modules\Selling\Application\StockAlertsCarry;
use Throwable;

/**
 * Every five minutes: the workspaces with back-in-stock alerts due (#199): a waiting alert whose product is active and
 * in stock (or untracked), or one past its date. Reads each shard on the owner connection (ids only, the partial index on
 * waiting alerts), then queues one NotifyBackInStock per workspace inside it. Suspended workspaces wait.
 *
 * The waiting products are read a page at a time (`--page`, keyset by product id), and between full sweeps only the
 * products changed since the shard's last run (with a two-minute overlap for writes still committing) are asked about:
 * a run no longer loads every waiting product id of the shard. A full sweep runs when the last one is older than
 * `selling.stock_alerts_full_sweep_minutes` (30), when the cache has no record of the last run (first run, Redis
 * emptied or down), or with `--full`: it picks up alerts whose product was back already but that had to wait (quiet
 * hours, a closed window).
 *
 * A workspace whose job stopped at the per-run cap (`selling.stock_alerts_per_run`) is queued again by the next run
 * (StockAlertsCarry), and a run that stopped at `--limit` workspaces does not move its shard's "last run" forward, so
 * the next run asks about the same changes again: neither waits for the next full sweep.
 */
final class StockAlertsCommand extends Command
{
    /** Writes that may still be committing when a run starts: the next run looks this far back again. */
    private const int OVERLAP_SECONDS = 120;

    protected $signature = 'selling:stock-alerts {--limit=1000} {--page=1000} {--full : Look at every waiting product, not only the changed ones}';

    protected $description = 'Queue back-in-stock alerts that are due';

    public function handle(TenantContext $tenant, Shards $shards): int
    {
        $queued = 0;
        $limit = max(1, (int) $this->option('limit'));
        $page = max(1, min(5000, (int) $this->option('page')));
        $carried = StockAlertsCarry::take();
        $seen = [];
        foreach ($shards->shardOwners() as $connection) {
            $startedAt = CarbonImmutable::now();
            $since = (bool) $this->option('full') ? null : self::changedSince($connection, $startedAt);
            $due = self::due(DB::connection($connection), $limit, $since, $page);
            foreach ($due as $workspaceId) {
                $tenant->run($workspaceId, function () use ($workspaceId): void {
                    NotifyBackInStock::dispatch($workspaceId);
                });
                $seen[$workspaceId] = true;
                $queued++;
            }
            // a run that stopped at --limit looks at the same changes again next time (its start is not remembered)
            if (count($due) < $limit) {
                self::remember($connection, $startedAt, $since === null);
            }
        }
        // the workspaces whose last run stopped at the per-run cap continue now, not at the next full sweep
        $carried = array_values(array_filter($carried, fn (string $id): bool => ! isset($seen[$id]) && Str::isUuid($id)));
        foreach (array_chunk($carried, 500) as $chunk) {
            foreach (Catalog::table('workspaces')->whereIn('id', $chunk)->whereNull('suspended_at')->pluck('id') as $workspaceId) {
                $workspaceId = (string) $workspaceId;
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
     * product is back in stock (asked through Commerce's InStockProducts: Selling never reads its table). With
     * `$changedSince`, only products changed since then count as back.
     *
     * @return list<string>
     */
    public static function due(ConnectionInterface $db, int $limit, ?DateTimeInterface $changedSince = null, int $page = 1000): array
    {
        $ids = fn (array $rows, string $column): array => array_values(array_map(fn (\stdClass $r): string => (string) $r->{$column}, $rows));
        $found = array_flip($ids($db->select(
            'select distinct a.workspace_id from selling_stock_alerts a join workspaces w on w.id = a.workspace_id and w.suspended_at is null'
            ." where a.status = 'waiting' and a.expires_at <= now() limit ?",
            [$limit],
        ), 'workspace_id'));

        $stock = app(InStockProducts::class);
        $after = '00000000-0000-0000-0000-000000000000';
        while (count($found) < $limit) {
            // one page of the waiting products, in product id order (selling_stock_alerts_due_idx)
            $products = $ids($db->select(
                "select distinct a.product_id from selling_stock_alerts a where a.status = 'waiting' and a.product_id > ?::uuid order by a.product_id limit ?",
                [$after, $page],
            ), 'product_id');
            if ($products === []) {
                break;
            }
            $after = $products[array_key_last($products)];
            $back = $stock->inStockOn($db, $products, $changedSince);
            if ($back !== []) {
                foreach ($ids($db->select(
                    'select distinct a.workspace_id from selling_stock_alerts a join workspaces w on w.id = a.workspace_id and w.suspended_at is null'
                    ." where a.status = 'waiting' and a.product_id = any(?::uuid[]) limit ?",
                    ['{'.implode(',', $back).'}', $limit],
                ), 'workspace_id') as $workspaceId) {
                    $found[$workspaceId] = true;
                }
            }
            if (count($products) < $page) {
                break;
            }
        }

        return array_slice(array_map('strval', array_keys($found)), 0, $limit);
    }

    /** Where this shard's run starts looking: null (a full sweep) or the last run's start, less the overlap. */
    public static function changedSince(string $connection, CarbonImmutable $now): ?CarbonImmutable
    {
        try {
            $last = Cache::get(self::key('last', $connection));
            $full = Cache::get(self::key('full', $connection));
        } catch (Throwable $e) {
            Log::warning('selling.stock_alerts_cache_unavailable', ['error' => $e::class]);

            return null;
        }
        $every = max(1, (int) config('selling.stock_alerts_full_sweep_minutes', 30));
        if (! is_int($last) || ! is_int($full) || $full < $now->subMinutes($every)->getTimestamp() || $last > $now->getTimestamp()) {
            return null;
        }

        return CarbonImmutable::createFromTimestamp($last - self::OVERLAP_SECONDS);
    }

    public static function remember(string $connection, CarbonImmutable $startedAt, bool $fullSweep): void
    {
        try {
            Cache::put(self::key('last', $connection), $startedAt->getTimestamp(), now()->addDay());
            if ($fullSweep) {
                Cache::put(self::key('full', $connection), $startedAt->getTimestamp(), now()->addDay());
            }
        } catch (Throwable $e) {
            Log::warning('selling.stock_alerts_cache_unavailable', ['error' => $e::class]); // the next run sweeps in full
        }
    }

    private static function key(string $what, string $connection): string
    {
        return "selling:stock-alerts:{$what}:{$connection}";
    }
}
