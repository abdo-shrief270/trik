<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Couriers\Application\Jobs\SendReviewRequest;

/**
 * Every five minutes: queue the review requests whose time came (#114). Reads across workspaces on each shard's owner
 * connection (ids only, through the partial index), then queues each job inside its own workspace.
 */
final class TickCommand extends Command
{
    protected $signature = 'couriers:tick {--limit=5000}';

    protected $description = 'Queue due review requests';

    public function handle(TenantContext $tenant, Shards $shards): int
    {
        $queued = 0;
        foreach ($shards->shardOwners() as $connection) {
            $due = DB::connection($connection)->select(
                // suspended workspaces wait, and resume when Trik reactivates them
                "select m.id, m.workspace_id from couriers_order_messages m join workspaces w on w.id = m.workspace_id and w.suspended_at is null where m.status = 'scheduled' and m.due_at <= now() order by m.due_at limit ?",
                [(int) $this->option('limit')],
            );
            foreach ($due as $row) {
                $tenant->run((string) $row->workspace_id, function () use ($row): void {
                    SendReviewRequest::dispatch((string) $row->id);
                });
            }
            $queued += count($due);
        }

        $this->info("Queued {$queued} review request(s).");

        return self::SUCCESS;
    }
}
