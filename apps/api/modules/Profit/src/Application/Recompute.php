<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Application\OrderCostInputs;
use Modules\Profit\Application\Jobs\RecomputeProfitDay;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Queues the profit of the days that a change touches (#220). The unit of work is one workspace day: its orders, its
 * ad spend and its message costs, then its rollup rows. A day's job is unique while queued and waits
 * `profit.recompute_delay` seconds, so a burst of changes (an import, a busy hour of orders) computes each day once.
 * Range changes (a product cost, a rate, the settings) are bounded to `profit.recompute_days` and to the days that have
 * orders or spend.
 */
final class Recompute
{
    public function __construct(private readonly TenantContext $tenant, private readonly WorkspaceLocale $locale) {}

    public function day(string $workspaceId, string $day): void
    {
        if (! Features::enabled('profit', $workspaceId)) {
            return;
        }
        $this->tenant->run($workspaceId, function () use ($workspaceId, $day): void {
            RecomputeProfitDay::dispatch($workspaceId, $day)->delay(max(0, (int) config('profit.recompute_delay', 60)));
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
    public function days(string $workspaceId, array $days): void
    {
        foreach (array_values(array_unique($days)) as $day) {
            $this->day($workspaceId, $day);
        }
    }

    /** Every day from $from to today that has computed orders or ad spend (at most `profit.recompute_days`). */
    public function since(string $workspaceId, string $from): void
    {
        if (! Features::enabled('profit', $workspaceId)) {
            return;
        }
        $floor = CarbonImmutable::now($this->locale->timezone($workspaceId))->subDays(max(1, (int) config('profit.recompute_days', 400)))->toDateString();
        $from = max($from, $floor);
        $days = $this->tenant->run($workspaceId, fn (): array => array_map(fn (\stdClass $r): string => substr((string) $r->day, 0, 10), DB::select(
            'select day from profit_orders where day >= ?::date group by day union select day from profit_ad_spend where day >= ?::date group by day',
            [$from, $from],
        )));
        $this->days($workspaceId, array_values($days));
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
