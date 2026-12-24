<?php

declare(strict_types=1);

namespace Modules\Confirmation\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Confirmation\Application\Jobs\AdvanceRun;
use Modules\Confirmation\Application\Jobs\ExpireAddressRequest;
use Modules\Confirmation\Application\ShopperCodes;

/**
 * Every minute: queue the runs whose next step is due (reminders, escalations, and any first
 * message whose job was lost), and the address requests nobody answered in time (#108). Reads across workspaces on the owner connection (ids only, through
 * the partial index), then queues each job inside its own workspace.
 */
final class TickCommand extends Command
{
    protected $signature = 'confirmation:tick {--limit=5000}';

    protected $description = 'Queue due confirmation reminders and escalations';

    public function handle(TenantContext $tenant, Shards $shards): int
    {
        $queued = 0;
        foreach ($shards->shardOwners() as $connection) { // each shard's database (ADR 0015)
            $due = DB::connection($connection)->select(
                // suspended workspaces (#423) are skipped: their runs wait, and resume when Trik reactivates them
                "select r.id, r.workspace_id from confirmation_runs r join workspaces w on w.id = r.workspace_id and w.suspended_at is null where r.status in ('pending', 'sent') and r.next_action_at <= now() order by r.next_action_at limit ?",
                [(int) $this->option('limit')],
            );
            // runs waiting for the customer to say what to change (#111): a person, when they don't
            $due = [...$due, ...DB::connection($connection)->select(
                "select r.id, r.workspace_id from confirmation_runs r join workspaces w on w.id = r.workspace_id and w.suspended_at is null where r.status = 'awaiting_change' and r.next_action_at <= now() order by r.next_action_at limit ?",
                [(int) $this->option('limit')],
            )];
            $queued += count($due);

            // address requests nobody answered in time (#108): a person takes them
            $expired = DB::connection($connection)->select(
                "select a.id, a.workspace_id from confirmation_address_requests a join workspaces w on w.id = a.workspace_id and w.suspended_at is null where a.status = 'awaiting' and a.expires_at <= now() order by a.expires_at limit ?",
                [(int) $this->option('limit')],
            );
            foreach ($expired as $row) {
                $tenant->run((string) $row->workspace_id, function () use ($row): void {
                    ExpireAddressRequest::dispatch((string) $row->id);
                });
            }
            $queued += count($expired);

            if (now()->minute === 7) { // once an hour: the thank-you pages' codes long past their time
                DB::connection($connection)->delete(ShopperCodes::pruneSql());
            }

            foreach ($due as $row) {
                // A statement, not `fn () => X::dispatch()`: PendingDispatch queues the job when it is destroyed, and the
                // arrow function hands it back out of run(), so it was queued after the workspace was cleared.
                $tenant->run((string) $row->workspace_id, function () use ($row): void {
                    AdvanceRun::dispatch((string) $row->id);
                });
            }
        }

        $this->info("Queued {$queued} run(s).");

        return self::SUCCESS;
    }
}
