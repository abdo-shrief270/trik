<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The live cost meter (#133): today and this month (the workspace's days) by category, number and source, from the
 * counters in one grouping-sets query (a month is at most days × numbers × 4 categories × 4 sources × 5 markets
 * rows), with the free tier per number (#134) and the budget (#136).
 */
final class CostMeter
{
    public function __construct(
        private readonly WorkspaceLocale $locale,
        private readonly FreeAllowance $allowance,
        private readonly Budgets $budgets,
    ) {}

    /** @return array<string, mixed> the `MessageCostMeter` shape */
    public function read(string $workspaceId): array
    {
        $tz = $this->locale->timezone($workspaceId);
        $now = CarbonImmutable::now($tz);
        $today = $now->toDateString();
        $rows = DB::select(<<<'SQL'
            select grouping(category) as gc, grouping(number_id) as gn, grouping(source) as gs, category, number_id, source,
                   sum(billable) filter (where day = ?::date) as tb, sum(free) filter (where day = ?::date) as tf, sum(cost_micros) filter (where day = ?::date) as tc,
                   sum(billable) as mb, sum(free) as mf, sum(cost_micros) as mc
            from message_costs_daily
            where workspace_id = ?::uuid and day >= ?::date
            group by grouping sets ((category), (number_id), (source), ())
            SQL, [$today, $today, $today, $workspaceId, $now->startOfMonth()->toDateString()]);

        $total = ['today' => CostTotals::zero(), 'month' => CostTotals::zero()];
        $by = ['category' => [], 'number_id' => [], 'source' => []];
        foreach ($rows as $r) {
            $pair = ['today' => CostTotals::of($r->tb, $r->tf, $r->tc), 'month' => CostTotals::of($r->mb, $r->mf, $r->mc)];
            $dimension = match (true) {
                (int) $r->gc === 0 => 'category',
                (int) $r->gn === 0 => 'number_id',
                (int) $r->gs === 0 => 'source',
                default => null,
            };
            if ($dimension === null) {
                $total = $pair;
            } else {
                $by[$dimension][] = ['key' => (string) $r->{$dimension}, ...$pair];
            }
        }
        foreach ($by as $k => $list) {
            usort($list, fn (array $a, array $b): int => [$b['month']['cost_micros'], $a['key']] <=> [$a['month']['cost_micros'], $b['key']]);
            $by[$k] = $list;
        }

        return [
            'currency' => 'USD',
            'timezone' => $tz,
            'today' => ['date' => $today, ...$total['today']],
            'month' => ['month' => $now->format('Y-m'), ...$total['month']],
            'local_estimate' => ['today' => LocalEstimate::egp($total['today']['cost_micros']), 'month' => LocalEstimate::egp($total['month']['cost_micros'])],
            'by_category' => $by['category'],
            'by_number' => $by['number_id'],
            'by_source' => $by['source'],
            'free_tier' => array_values($this->allowance->forNumbers($workspaceId)),
            'budget' => $this->budgets->has($workspaceId) ? $this->budgets->status($workspaceId) : null,
        ];
    }
}
