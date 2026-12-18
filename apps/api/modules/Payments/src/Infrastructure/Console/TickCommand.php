<?php

declare(strict_types=1);

namespace Modules\Payments\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Payments\Application\Jobs\ExpireDeposit;
use Modules\Payments\Application\Jobs\RemindDeposit;
use Modules\Payments\Application\PaymentLinks;

/**
 * Every minute: deposits nobody paid in time (expire → the call queue) and those halfway there without a reminder
 * (#191). Reads each shard on the owner connection (ids only, the partial index on open deposits), then queues each
 * job inside its own workspace. Suspended workspaces wait.
 */
final class TickCommand extends Command
{
    protected $signature = 'payments:tick {--limit=5000}';

    protected $description = 'Expire and remind open deposits; expire payment links';

    public function handle(TenantContext $tenant, Shards $shards): int
    {
        $queued = 0;
        $limit = (int) $this->option('limit');
        foreach ($shards->shardOwners() as $connection) {
            $expired = DB::connection($connection)->select(
                "select d.id, d.workspace_id from payments_deposits d join workspaces w on w.id = d.workspace_id and w.suspended_at is null where d.status = 'requested' and d.expires_at <= now() order by d.expires_at limit ?",
                [$limit],
            );
            foreach ($expired as $row) {
                $tenant->run((string) $row->workspace_id, function () use ($row): void {
                    ExpireDeposit::dispatch((string) $row->id);
                });
            }
            $remind = DB::connection($connection)->select(
                "select d.id, d.workspace_id from payments_deposits d join workspaces w on w.id = d.workspace_id and w.suspended_at is null where d.status = 'requested' and d.reminded_at is null"
                .' and d.expires_at > now() and d.created_at + (d.expires_at - d.created_at) / 2 <= now() order by d.expires_at limit ?',
                [$limit],
            );
            foreach ($remind as $row) {
                $tenant->run((string) $row->workspace_id, function () use ($row): void {
                    RemindDeposit::dispatch((string) $row->id);
                });
            }
            // payment links (#215) past their time: closed in their workspace (a deposit's link follows its deposit)
            $links = DB::connection($connection)->select(
                "select l.id, l.workspace_id from payments_links l join workspaces w on w.id = l.workspace_id and w.suspended_at is null where l.status = 'open' and l.purpose <> 'deposit' and l.expires_at <= now() order by l.expires_at limit ?",
                [$limit],
            );
            foreach ($links as $row) {
                $tenant->run((string) $row->workspace_id, function () use ($row): void {
                    app(PaymentLinks::class)->expire((string) $row->id);
                });
            }
            $queued += count($expired) + count($remind) + count($links);
        }
        $this->info("Handled {$queued} deposit job(s) and expired link(s).");

        return self::SUCCESS;
    }
}
