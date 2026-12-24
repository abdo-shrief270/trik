<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Console;

use App\Support\Features\Features;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Profit\Application\AdSpendSources;
use Modules\Profit\Application\Jobs\SyncAdAccount;
use Modules\Profit\Application\Recompute;

/**
 * Every six hours (#222, #220): queues a sync of every connected ad account (feature `ad_spend`), and recomputes
 * yesterday and today of each workspace with computed profit (feature `profit`), so the day's message costs and late
 * changes settle without an order change. Reads ids across workspaces on each shard's owner connection, then queues each
 * job inside its own workspace. Suspended workspaces are skipped.
 */
final class TickCommand extends Command
{
    protected $signature = 'profit:tick {--limit=5000}';

    protected $description = 'Queue ad account syncs and settle recent profit days';

    public function handle(TenantContext $tenant, Shards $shards, Recompute $recompute, AdSpendSources $sources): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $accounts = 0;
        $workspaces = 0;
        foreach ($shards->shardOwners() as $connection) {
            foreach (DB::connection($connection)->select(
                "select a.id, a.workspace_id from profit_ad_accounts a join workspaces w on w.id = a.workspace_id and w.suspended_at is null
                 where a.status = 'active' or a.last_error in ('rate-limited', 'unavailable') order by a.last_synced_at nulls first limit ?",
                [$limit],
            ) as $row) {
                if (! Features::enabled('ad_spend', (string) $row->workspace_id) || ! $sources->available((string) $row->workspace_id)) {
                    continue;
                }
                $tenant->run((string) $row->workspace_id, function () use ($row): void {
                    SyncAdAccount::dispatch((string) $row->workspace_id, (string) $row->id);
                });
                $accounts++;
            }
            $since = CarbonImmutable::now('UTC')->subDays(3)->toDateString();
            foreach (DB::connection($connection)->select(
                'select distinct p.workspace_id from profit_orders p join workspaces w on w.id = p.workspace_id and w.suspended_at is null where p.day >= ?::date limit ?',
                [$since, $limit],
            ) as $row) {
                $ws = (string) $row->workspace_id;
                $today = CarbonImmutable::now($recompute->timezone($ws));
                $recompute->days($ws, [$today->subDay()->toDateString(), $today->toDateString()]);
                $workspaces++;
            }
        }
        $this->info("Queued {$accounts} ad account sync(s); settling {$workspaces} workspace(s).");

        return self::SUCCESS;
    }
}
