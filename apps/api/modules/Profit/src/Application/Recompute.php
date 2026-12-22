<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Application\OrderCostInputs;
use Modules\Profit\Application\Jobs\RecomputeProfitDay;
use Modules\Profit\Application\Jobs\RecomputeProfitSince;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Queues the profit of the days that a change touches (#220). The unit of work is one workspace day: its orders, its
 * ad spend and its message costs, then its rollup rows. A day's job is unique while queued and waits
 * `profit.recompute_delay` seconds, so a burst of changes (an import, a busy hour of orders) computes each day once.
 * Range changes (a product cost, a rate, the settings) are bounded to `profit.recompute_days` and to the days that have
 * orders, computed profit or spend; those days are found in the queue (RecomputeProfitSince), not in the request.
 */
final class Recompute
{
    public function __construct(private readonly TenantContext $tenant, private readonly WorkspaceLocale $locale) {}

    /** The day recomputed after `profit.recompute_delay` seconds, plus `$later` (a backfill's stagger). */
    public function day(string $workspaceId, string $day, int $later = 0): void
    {
        if (! Features::enabled('profit', $workspaceId)) {
            return;
        }
        $this->tenant->run($workspaceId, function () use ($workspaceId, $day, $later): void {
            RecomputeProfitDay::dispatch($workspaceId, $day)->delay(max(0, (int) config('profit.recompute_delay', 60)) + max(0, $later));
        });
    }

    /** The day an order was placed on (workspace time), recomputed. */
    public function order(string $workspaceId, string $placedAt): void
    {
        $this->day($workspaceId, $this->dayOf($workspaceId, $placedAt));
    }

    /**
     * The days these orders were placed on (workspace time).
     *
     * @param  list<string>  $orderIds
     */
    public function orders(string $workspaceId, array $orderIds): void
    {
        $tz = $this->locale->timezone($workspaceId);
        $days = $this->tenant->run($workspaceId, fn (): array => app(OrderCostInputs::class)->placedDays($orderIds, $tz));
        $this->days($workspaceId, array_values(array_unique($days)));
    }

    /** @param list<string> $days */
    public function days(string $workspaceId, array $days, int $after = 0, int $spread = 0): void
    {
        $days = array_values(array_unique($days));
        $count = max(1, count($days));
        foreach ($days as $i => $day) {
            // a backfill spreads the days evenly over `$spread` seconds from `$after` on, instead of all at once
            $this->day($workspaceId, $day, max(0, $after) + intdiv($i * max(0, $spread), $count));
        }
    }

    /**
     * Every day from $from to today that has orders, computed profit or ad spend (at most `profit.recompute_days` back),
     * found and queued by a job (RecomputeProfitSince): days never computed before (orders placed before `profit` was
     * turned on, a 90-day import) are filled in too.
     */
    public function since(string $workspaceId, string $from, int $after = 0, int $spread = 0): void
    {
        if (! Features::enabled('profit', $workspaceId)) {
            return;
        }
        $from = max($from, $this->floor($workspaceId));
        $this->tenant->run($workspaceId, function () use ($workspaceId, $from, $after, $spread): void {
            $job = RecomputeProfitSince::dispatch($workspaceId, $from, max(0, $spread));
            if ($after > 0) {
                $job->delay($after);
            }
        });
    }

    /**
     * The days from $from on (workspace time) with orders, computed profit or ad spend, within the floor.
     *
     * @return list<string>
     */
    public function daysSince(string $workspaceId, string $from): array
    {
        $tz = $this->locale->timezone($workspaceId);
        $from = max($from, $this->floor($workspaceId));
        $days = array_map(fn (\stdClass $r): string => substr((string) $r->day, 0, 10), DB::select(
            'select day from profit_orders where day >= ?::date group by day union select day from profit_ad_spend where day >= ?::date group by day',
            [$from, $from],
        ));
        $days = [...$days, ...app(OrderCostInputs::class)->placedDaysSince($from, $tz)];
        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }

    private function floor(string $workspaceId): string
    {
        return CarbonImmutable::now($this->locale->timezone($workspaceId))->subDays(max(1, (int) config('profit.recompute_days', 400)))->toDateString();
    }

    /** The settings changed: the recent days. */
    public function recent(string $workspaceId): void
    {
        $this->since($workspaceId, '2000-01-01');
    }

    public function timezone(string $workspaceId): string
    {
        return $this->locale->timezone($workspaceId);
    }

    public function dayOf(string $workspaceId, string $instant): string
    {
        return CarbonImmutable::parse($instant)->setTimezone($this->locale->timezone($workspaceId))->toDateString();
    }
}
