<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

use Illuminate\Support\Facades\DB;

/**
 * The free service tier (#134): Meta gives each number `message_costs.free_service_per_number` (1,000) free service
 * messages a month (since 2026-10-01); the first ones each month are free. Used = service messages delivered this
 * month (the workspace's month; Meta resets at midnight in the WhatsApp Business account's time zone, see the
 * README), up to the allowance. One query.
 */
final class FreeAllowance
{
    public static function allowance(): int
    {
        $n = config('message_costs.free_service_per_number');

        return is_numeric($n) ? max(0, (int) $n) : 1000;
    }

    /**
     * @param  list<string>|null  $numberIds  null: every number with service messages this month
     * @return array<string, array{number_id: string, allowance: int, service_messages: int, used: int, remaining: int}>
     */
    public function forNumbers(string $workspaceId, ?array $numberIds = null): array
    {
        if ($numberIds === []) {
            return [];
        }
        // the workspace's month, in SQL (its time zone from the workspace's row): one query
        $sql = 'select number_id, sum(billable + free) as n from message_costs_daily where workspace_id = ?::uuid'
            ." and day >= date_trunc('month', now() at time zone coalesce((select timezone from workspaces where id = ?::uuid), 'Africa/Cairo'))::date and category = 'service'";
        $bindings = [$workspaceId, $workspaceId];
        if ($numberIds !== null) {
            $sql .= ' and number_id = any(?::uuid[])';
            $bindings[] = '{'.implode(',', $numberIds).'}';
        }
        $counts = [];
        foreach (DB::select($sql.' group by number_id', $bindings) as $r) {
            $counts[(string) $r->number_id] = (int) $r->n;
        }

        $allowance = self::allowance();
        $out = [];
        foreach ($numberIds ?? array_keys($counts) as $id) {
            $n = $counts[$id] ?? 0;
            $used = min($n, $allowance);
            $out[$id] = ['number_id' => $id, 'allowance' => $allowance, 'service_messages' => $n, 'used' => $used, 'remaining' => $allowance - $used];
        }

        return $out;
    }
}
