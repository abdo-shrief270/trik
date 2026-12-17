<?php

declare(strict_types=1);

namespace Modules\Developer\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Developer\Application\Jobs\DeliverWebhooks;

/**
 * Every minute (each shard's owner connection, ids only, across workspaces): wakes the webhook drain (#285) for
 * workspaces with deliveries due (a retry's time came, a lease ran out, a lost queue push). With `--prune` (daily):
 * deletes delivery logs older than `developer.webhooks.retention_days` (30) and one-time codes older than
 * `developer.otp.keep_days` (7: they hold the phone number), in bounded batches.
 */
final class SweepCommand extends Command
{
    protected $signature = 'developer:sweep {--prune : delete old delivery logs and one-time codes}';

    protected $description = 'Wake due developer webhooks; prune old deliveries and one-time codes';

    public function handle(TenantContext $context, Shards $shards): int
    {
        $woken = 0;
        $pruned = 0;
        foreach ($shards->shardOwners() as $connection) {
            $owner = DB::connection($connection);
            if ($this->option('prune')) {
                foreach ([
                    ['developer_webhook_deliveries', now()->subDays((int) config('developer.webhooks.retention_days', 30)), "status <> 'pending'"],
                    ['developer_otp_codes', now()->subDays((int) config('developer.otp.keep_days', 7)), 'true'],
                ] as [$table, $before, $extra]) {
                    do {
                        $n = $owner->delete("delete from {$table} where id in (select id from {$table} where created_at < ? and {$extra} limit 10000)", [$before]);
                        $pruned += $n;
                    } while ($n === 10000);
                }

                continue;
            }

            $due = $owner->table('developer_webhook_deliveries')->where('status', 'pending')->where('next_attempt_at', '<=', now())
                ->distinct()->limit(5000)->pluck('workspace_id');
            foreach ($due as $workspaceId) {
                // a statement: PendingDispatch queues on destruction, which must happen inside the workspace
                $context->run((string) $workspaceId, function () use ($workspaceId): void {
                    DeliverWebhooks::dispatch((string) $workspaceId);
                });
                $woken++;
            }
        }

        $this->info($this->option('prune') ? "Pruned {$pruned} row(s)." : "Woke {$woken} workspace(s).");

        return self::SUCCESS;
    }
}
