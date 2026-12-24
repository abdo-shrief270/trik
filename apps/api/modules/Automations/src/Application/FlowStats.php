<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use Illuminate\Support\Facades\DB;
use Modules\MessageCosts\Application\LocalEstimate;

/**
 * Flow analytics (#253): how many customers reached each step, how many it did, skipped (and why) or failed, and what
 * each step cost (estimated); the runs by status and exit. Two grouped queries on the automation's indexes; runs pruned
 * after `automations.keep_days` drop out.
 */
final class FlowStats
{
    /** @return array{runs: object, exits: object, steps: list<array<string, mixed>>, cost_micros: int, cost_egp: array<string, mixed>} */
    public function forAutomation(string $automationId): array
    {
        $runs = [];
        $exits = [];
        foreach (DB::select('select status, exit_reason, count(*) as n from automations_runs where automation_id = ? group by status, exit_reason', [$automationId]) as $r) {
            $runs[(string) $r->status] = ($runs[(string) $r->status] ?? 0) + (int) $r->n;
            if ($r->exit_reason !== null) {
                $exits[(string) $r->exit_reason] = (int) $r->n;
            }
        }
        /** @var array<string, array{step_id: string, type: string, reached: int, done: int, skipped: int, failed: int, waiting: int, codes: array<string, int>, cost_micros: int}> $steps */
        $steps = [];
        $cost = 0;
        foreach (DB::select(
            'select step_id, step_type, status, code, count(*) as n, coalesce(sum(cost_micros), 0) as cost from automations_run_steps'
            .' where automation_id = ? group by step_id, step_type, status, code order by step_id',
            [$automationId],
        ) as $r) {
            $id = (string) $r->step_id;
            $steps[$id] ??= ['step_id' => $id, 'type' => (string) $r->step_type, 'reached' => 0, 'done' => 0, 'skipped' => 0, 'failed' => 0, 'waiting' => 0, 'codes' => [], 'cost_micros' => 0];
            $n = (int) $r->n;
            $steps[$id]['reached'] += $n;
            $status = match ((string) $r->status) {
                'done' => 'done', 'skipped' => 'skipped', 'failed' => 'failed', default => 'waiting',
            };
            $steps[$id][$status] += $n;
            if ($r->code !== null) {
                $steps[$id]['codes'][(string) $r->code] = ($steps[$id]['codes'][(string) $r->code] ?? 0) + $n;
            }
            $steps[$id]['cost_micros'] += (int) $r->cost;
            $cost += (int) $r->cost;
        }

        // maps by name: objects also when they are empty, as the contract says (an empty PHP array is a JSON list)
        return ['runs' => (object) $runs, 'exits' => (object) $exits, 'steps' => array_map(fn (array $s): array => [...$s, 'codes' => (object) $s['codes']], array_values($steps)), 'cost_micros' => $cost, 'cost_egp' => LocalEstimate::egp($cost)];
    }
}
