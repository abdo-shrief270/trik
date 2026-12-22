<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The usage meter (#152, ADR 0007): one row per processed order, i.e. an order that entered Trik, whatever its source
 * (a store webhook, the store's backfill, chat). Counted once by order id (primary key (workspace, order); `on
 * conflict do nothing`), at the time it entered Trik (`orders_orders.created_at`), so a redelivered webhook, an update or
 * a replay never counts twice and a late count lands in the right period.
 *
 * - An order placed more than `billing.meter.history_days` before it entered Trik is the store's history (the initial
 *   backfill imports 90 days): not a processed order.
 * - Two ways in, both idempotent: the OrderChanged listener (created) counts at once; `reconcile()` (the cycle, before
 *   a period is closed) inserts whatever a lost event missed, set-based from the orders table.
 * - A counted order stays counted when it is cancelled or deleted.
 *
 * Reads `orders_orders` directly (set-based, like the demo dataset): the Orders module has no "orders entered between"
 * reader, and the rule must be one SQL statement to stay idempotent under concurrency. Inside the workspace (RLS).
 */
final class UsageMeter
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** Counts one order (no-op when it is already counted or is the store's history). */
    public function record(string $orderId): void
    {
        $this->insertFrom('o.id = ?', [$orderId]);
    }

    /** Counts every order that entered Trik in [$from, $to) and isn't counted yet. @return int orders added */
    public function reconcile(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return $this->insertFrom('o.created_at >= ? and o.created_at < ?', [$from, $to]);
    }

    public function count(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) DB::table('billing_usage')->where('workspace_id', $this->tenant->require())
            ->where('counted_at', '>=', $from)->where('counted_at', '<', $to)->count();
    }

    /**
     * The orders of [$from, $to) that count towards the overage (#591 follow-up): every counted order but those whose
     * confirmation the overage setting held back (`gate` blocked). The invoice, the usage figures and a setting change's
     * carry use it, so an order held back is never billed and doesn't use the cap's room.
     */
    public function billable(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) DB::table('billing_usage')->where('workspace_id', $this->tenant->require())
            ->where('counted_at', '>=', $from)->where('counted_at', '<', $to)
            ->where(fn ($q) => $q->whereNull('gate')->orWhere('gate', '<>', 'blocked'))->count();
    }

    /**
     * For the overage decision on $orderId (under the subscription's row lock, AccessCache::confirmationBlocked): the
     * period's orders that count before it. Those already decided and let through (`gate` allowed), and those not
     * decided (never sent for confirmation, or not decided yet) that entered Trik before it (by `counted_at`, then
     * order id). Held-back orders and the orders that entered after it don't count. An order that isn't on the meter
     * (the store's history) is decided after every undecided order.
     */
    public function decidedBefore(string $orderId, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $workspaceId = $this->tenant->require();
        $own = DB::table('billing_usage')->where('workspace_id', $workspaceId)->where('order_id', $orderId)->value('counted_at');
        $query = DB::table('billing_usage')->where('workspace_id', $workspaceId)
            ->where('counted_at', '>=', $from)->where('counted_at', '<', $to)->where('order_id', '<>', $orderId);
        if ($own === null) {
            return (int) $query->where(fn ($q) => $q->whereNull('gate')->orWhere('gate', '<>', 'blocked'))->count();
        }

        return (int) $query->where(fn ($q) => $q->where('gate', 'allowed')
            ->orWhere(fn ($u) => $u->whereNull('gate')->whereRaw('(counted_at, order_id) < (?::timestamptz, ?::uuid)', [$own, $orderId])))->count();
    }

    /** Writes the overage decision for an order on the meter (no-op when the order isn't on it). Under the row lock. */
    public function decide(string $orderId, bool $blocked): void
    {
        DB::table('billing_usage')->where('workspace_id', $this->tenant->require())->where('order_id', $orderId)
            ->update(['gate' => $blocked ? 'blocked' : 'allowed']);
    }

    /** @return list<array{date: string, orders: int}> every day of [$from, $to) in $timezone up to $until's day, zeros included */
    public function byDay(CarbonImmutable $from, CarbonImmutable $to, string $timezone, ?CarbonImmutable $until = null): array
    {
        $rows = DB::table('billing_usage')->where('workspace_id', $this->tenant->require())
            ->where('counted_at', '>=', $from)->where('counted_at', '<', $to)
            ->selectRaw('(counted_at at time zone ?)::date as day, count(*) as n', [$timezone])
            ->groupByRaw('1')->pluck('n', 'day')->all();

        $days = [];
        $day = $from->setTimezone($timezone)->startOfDay();
        $end = $until !== null ? min($to, $until->setTimezone($timezone)->endOfDay())->setTimezone($timezone) : $to->setTimezone($timezone);
        for ($i = 0; $day->lessThan($end) && $i < 400; $i++, $day = $day->addDay()) {
            $date = $day->toDateString();
            $days[] = ['date' => $date, 'orders' => (int) ($rows[$date] ?? 0)];
        }

        return $days;
    }

    /** @param list<mixed> $bindings */
    private function insertFrom(string $where, array $bindings): int
    {
        $days = max(0, (int) config('billing.meter.history_days', 7));

        return DB::affectingStatement(
            'insert into billing_usage (workspace_id, order_id, counted_at)'
            .' select o.workspace_id, o.id, o.created_at from orders_orders o'
            ." where o.workspace_id = ? and {$where}"
            .' and (o.placed_at is null or o.placed_at >= o.created_at - make_interval(days => ?))'
            .' on conflict do nothing',
            [$this->tenant->require(), ...$bindings, $days],
        );
    }
}
