<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use Illuminate\Support\Facades\DB;
use Modules\MessageCosts\Application\LocalEstimate;

/**
 * Every automation's recent numbers in one call (W41): runs started, messages sent and their estimated cost over the
 * last `days` days. Two grouped queries on the time indexes, in the active workspace (row-level security); runs pruned
 * after `automations.keep_days` drop out. An automation with nothing in the window is left out (the client shows 0).
 */
final class AutomationSummary
{
    public const int MAX_DAYS = 90;

    /** @return array<string, array{runs: int, completed: int, failed: int, messages: int, cost_micros: int}> automation id => numbers */
    public function recent(string $workspaceId, int $days): array
    {
        $since = now()->subDays(max(1, min(self::MAX_DAYS, $days)));
        $out = [];
        $blank = ['runs' => 0, 'completed' => 0, 'failed' => 0, 'messages' => 0, 'cost_micros' => 0];
        foreach (DB::select(
            "select automation_id, count(*) as runs, count(*) filter (where status = 'completed') as completed, count(*) filter (where status = 'failed') as failed"
            .' from automations_runs where workspace_id = ? and created_at >= ? group by automation_id',
            [$workspaceId, $since],
        ) as $r) {
            $out[(string) $r->automation_id] = ['runs' => (int) $r->runs, 'completed' => (int) $r->completed, 'failed' => (int) $r->failed] + $blank;
        }
        foreach (DB::select(
            "select automation_id, count(*) filter (where message_id is not null and status = 'done') as messages, coalesce(sum(cost_micros), 0) as cost"
            .' from automations_run_steps where workspace_id = ? and created_at >= ? group by automation_id',
            [$workspaceId, $since],
        ) as $r) {
            $id = (string) $r->automation_id;
            $out[$id] = ['messages' => (int) $r->messages, 'cost_micros' => (int) $r->cost] + ($out[$id] ?? $blank);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function egp(int $micros): array
    {
        return LocalEstimate::egp($micros);
    }
}
