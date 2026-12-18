<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Couriers\Application\Jobs\ExpireRescue;
use Modules\Couriers\Application\Jobs\PollShipment;
use Modules\Couriers\Application\Jobs\SendRescue;
use Modules\Couriers\Application\Jobs\SendReviewRequest;

/**
 * Every five minutes, on each shard's owner connection (ids only, each through its partial index), then a job inside each
 * workspace: due review requests (#114), delivery rescues held through quiet hours and those nobody answered (#196), and
 * shipments whose tracking is due to be polled because their webhooks are late (#202). Suspended workspaces wait.
 */
final class TickCommand extends Command
{
    protected $signature = 'couriers:tick {--limit=5000}';

    protected $description = 'Queue due review requests, delivery rescues and tracking polls';

    public function handle(TenantContext $tenant, Shards $shards): int
    {
        $limit = (int) $this->option('limit');
        $counts = ['reviews' => 0, 'rescues' => 0, 'expired' => 0, 'polls' => 0];
        foreach ($shards->shardOwners() as $connection) {
            $db = DB::connection($connection);
            $active = 'join workspaces w on w.id = x.workspace_id and w.suspended_at is null';
            $jobs = [
                'reviews' => ["select x.id, x.workspace_id from couriers_order_messages x {$active} where x.status = 'scheduled' and x.due_at <= now() order by x.due_at limit ?", static function (string $id): void {
                    SendReviewRequest::dispatch($id);
                }],
                'rescues' => ["select x.id, x.workspace_id from couriers_rescues x {$active} where x.status = 'scheduled' and x.due_at <= now() order by x.due_at limit ?", static function (string $id): void {
                    SendRescue::dispatch($id);
                }],
                'expired' => ["select x.id, x.workspace_id from couriers_rescues x {$active} where x.status in ('sent', 'awaiting_address') and x.expires_at <= now() order by x.expires_at limit ?", static function (string $id): void {
                    ExpireRescue::dispatch($id);
                }],
                'polls' => ["select x.id, x.workspace_id from couriers_shipments x {$active} where x.next_poll_at is not null and x.next_poll_at <= now() and x.status is distinct from 'delivered' and x.status is distinct from 'returned' order by x.next_poll_at limit ?", static function (string $id): void {
                    PollShipment::dispatch($id);
                }],
            ];
            foreach ($jobs as $name => [$sql, $dispatch]) {
                $max = $name === 'polls' ? min($limit, max(1, (int) config('trik.couriers.poll_limit', 2000))) : $limit;
                foreach ($db->select($sql, [$max]) as $row) {
                    // a statement, not an arrow function: the job is pushed inside the workspace, never after it
                    $tenant->run((string) $row->workspace_id, function () use ($dispatch, $row): void {
                        $dispatch((string) $row->id);
                    });
                    $counts[$name]++;
                }
            }
        }

        $this->info(sprintf('Queued %d review request(s), %d rescue(s), %d expiry(ies), %d tracking poll(s).', ...array_values($counts)));

        return self::SUCCESS;
    }
}
