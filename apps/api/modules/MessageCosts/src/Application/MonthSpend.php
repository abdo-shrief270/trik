<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Workspaces\Application\WorkspaceLocale;

/** What the active workspace spent this month (its time zone), from the counters: one query. */
final class MonthSpend
{
    public function __construct(private readonly WorkspaceLocale $locale) {}

    /** @return array{month: string, start: CarbonImmutable, timezone: string, total: int, by_category: array<string, int>} */
    public function of(string $workspaceId): array
    {
        $tz = $this->locale->timezone($workspaceId);
        $start = CarbonImmutable::now($tz)->startOfMonth();
        $rows = DB::select('select category, sum(cost_micros) as c from message_costs_daily where workspace_id = ?::uuid and day >= ?::date group by category',
            [$workspaceId, $start->toDateString()]);
        $by = [];
        foreach ($rows as $r) {
            $by[(string) $r->category] = (int) $r->c;
        }

        return ['month' => $start->format('Y-m'), 'start' => $start, 'timezone' => $tz, 'total' => array_sum($by), 'by_category' => $by];
    }
}
