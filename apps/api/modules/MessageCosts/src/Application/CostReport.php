<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

use Illuminate\Support\Facades\DB;

/**
 * The message cost report (#145): spend between two days (the workspace's), by category, number, source, market and
 * day, from the counters in one grouping-sets query. Inside the active workspace.
 */
final class CostReport
{
    /** @return array{totals: array<string, int>, local_estimate: array<string, mixed>, by_category: list<array<string, mixed>>, by_number: list<array<string, mixed>>, by_source: list<array<string, mixed>>, by_market: list<array<string, mixed>>, daily: list<array<string, mixed>>} */
    public function report(string $workspaceId, string $fromDay, string $toDay): array
    {
        $rows = DB::select(<<<'SQL'
            select grouping(category) as gc, grouping(number_id) as gn, grouping(source) as gs, grouping(market) as gm, grouping(day) as gd,
                   category, number_id, source, market, day::text as day, sum(billable) as b, sum(free) as f, sum(cost_micros) as c
            from message_costs_daily
            where workspace_id = ?::uuid and day between ?::date and ?::date
            group by grouping sets ((category), (number_id), (source), (market), (day), ())
            SQL, [$workspaceId, $fromDay, $toDay]);

        $totals = CostTotals::zero();
        $by = ['category' => [], 'number_id' => [], 'source' => [], 'market' => []];
        $daily = [];
        foreach ($rows as $r) {
            $t = CostTotals::of($r->b, $r->f, $r->c);
            foreach (['category' => 'gc', 'number_id' => 'gn', 'source' => 'gs', 'market' => 'gm'] as $dim => $flag) {
                if ((int) $r->{$flag} === 0) {
                    $by[$dim][] = ['key' => (string) $r->{$dim}, ...$t];

                    continue 2;
                }
            }
            if ((int) $r->gd === 0) {
                $daily[] = ['date' => (string) $r->day, ...$t];
            } else {
                $totals = $t;
            }
        }
        foreach ($by as $k => $list) {
            usort($list, fn (array $a, array $b): int => [$b['cost_micros'], $a['key']] <=> [$a['cost_micros'], $b['key']]);
            $by[$k] = $list;
        }
        usort($daily, fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return [
            'totals' => $totals,
            'local_estimate' => LocalEstimate::egp($totals['cost_micros']),
            'by_category' => $by['category'],
            'by_number' => $by['number_id'],
            'by_source' => $by['source'],
            'by_market' => $by['market'],
            'daily' => $daily,
        ];
    }

    /**
     * @param  list<string>  $broadcastIds
     * @return array<string, array{billable: int, free: int, cost_micros: int}> per broadcast id
     */
    public function broadcasts(array $broadcastIds): array
    {
        if ($broadcastIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::select('select broadcast_id, billable, free, cost_micros from message_costs_broadcasts where broadcast_id = any(?::uuid[])', ['{'.implode(',', $broadcastIds).'}']) as $r) {
            $out[(string) $r->broadcast_id] = ['billable' => (int) $r->billable, 'free' => (int) $r->free, 'cost_micros' => (int) $r->cost_micros];
        }

        return $out;
    }

    /**
     * Spend between two days, all categories (the dashboard and the digest).
     *
     * @return array{messages: int, billable: int, free: int, cost_micros: int}
     */
    public function total(string $workspaceId, string $fromDay, string $toDay): array
    {
        $r = DB::selectOne('select sum(billable) as b, sum(free) as f, sum(cost_micros) as c from message_costs_daily where workspace_id = ?::uuid and day between ?::date and ?::date',
            [$workspaceId, $fromDay, $toDay]);

        return CostTotals::of($r->b ?? 0, $r->f ?? 0, $r->c ?? 0);
    }
}
