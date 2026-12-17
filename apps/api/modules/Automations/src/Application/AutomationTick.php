<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Modules\Automations\Application\Jobs\AdvanceRun;
use Modules\Automations\Application\Jobs\RunScheduledTrigger;

/**
 * The minute tick's work (`automations:tick`): ids read on a shard's owner connection through partial indexes
 * (suspended workspaces left out), then the work done inside each workspace.
 */
final class AutomationTick
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * Runs whose wait is over, and runs left `running` by a dead worker.
     *
     * @return array<string, list<string>> workspace id => run ids
     */
    public function dueRuns(Connection $db, int $limit): array
    {
        $join = 'from automations_runs r join workspaces w on w.id = r.workspace_id and w.suspended_at is null';
        $stuck = $db->select("select r.id, r.workspace_id {$join} where r.status = 'running' and r.updated_at < ? order by r.updated_at limit ?",
            [now()->subMinutes((int) config('automations.stuck_minutes', 10)), $limit]);
        $stuckIds = array_column($stuck, 'id');
        if ($stuckIds !== []) {
            // picked up: not again for another stuck_minutes, so the oldest never crowd out the rest
            $db->update("update automations_runs set updated_at = ? where status = 'running' and id = any(?::uuid[])",
                [now(), '{'.implode(',', $stuckIds).'}']);
        }
        $rows = [
            ...$db->select("select r.id, r.workspace_id {$join} where r.status = 'waiting' and r.next_at <= ? order by r.next_at limit ?", [now(), $limit]),
            ...$stuck,
        ];
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->workspace_id][] = (string) $row->id;
        }

        return $out;
    }

    /**
     * Active automations whose trigger the tick finds (abandoned carts, customers without an order).
     *
     * @return array<string, list<string>> workspace id => automation ids
     */
    public function scheduledAutomations(Connection $db): array
    {
        $out = [];
        foreach ($db->select(
            'select a.id, a.workspace_id from automations_automations a join workspaces w on w.id = a.workspace_id and w.suspended_at is null'
            ." where a.status = 'active' and a.trigger_type in ('cart_abandoned', 'customer_inactive') order by a.workspace_id, a.id",
        ) as $row) {
            $out[(string) $row->workspace_id][] = (string) $row->id;
        }

        return $out;
    }

    /** @param list<string> $runIds */
    public function wake(string $workspaceId, array $runIds): int
    {
        // a statement, not an arrow function's value: the jobs must be queued inside the workspace
        $this->tenant->run($workspaceId, function () use ($runIds): void {
            foreach ($runIds as $id) {
                AdvanceRun::dispatch($id);
            }
        });

        return count($runIds);
    }

    /**
     * Queues each automation's scheduled trigger inside its workspace (Jobs\RunScheduledTrigger): the tick only reads
     * ids, so a big day of carts or win-backs never holds up the waits of the next minute.
     *
     * @param  list<string>  $automationIds
     */
    public function runScheduled(string $workspaceId, array $automationIds): int
    {
        // a statement, not an arrow function's value: the jobs must be queued inside the workspace
        $this->tenant->run($workspaceId, function () use ($automationIds): void {
            foreach ($automationIds as $id) {
                RunScheduledTrigger::dispatch($id);
            }
        });

        return count($automationIds);
    }

    /** Finished runs older than `automations.keep_days`, by id (UUIDv7: time-ordered), 5,000 a statement. */
    public function prune(Connection $db): int
    {
        $ms = (int) now()->subDays(max(1, (int) config('automations.keep_days', 90)))->getPreciseTimestamp(3);
        $hex = str_pad(dechex($ms), 12, '0', STR_PAD_LEFT);
        $bound = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-7000-8000-000000000000';
        $deleted = 0;
        do {
            $n = $db->delete(
                "delete from automations_runs where id in (select id from automations_runs where id < ?::uuid and status in ('completed', 'exited', 'failed') limit 5000)",
                [$bound],
            );
            $deleted += $n;
        } while ($n === 5000);

        return $deleted;
    }
}
