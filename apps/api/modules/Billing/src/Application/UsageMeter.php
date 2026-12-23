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
     * For the overage decision on $orderId (under the subscription's row lock, AccessCache::confirmationBlocked): counts
     * the order on the meter (idempotent, like record()) and returns the period's orders that count before it, in one
     * statement (billing polish 2026-12-22: the order's own `counted_at` comes back from the insert, or from its row in
     * the same statement, instead of a read of its own). They are:
     *  - those already decided and let through (`gate` allowed);
     *  - those not sent for confirmation (`gate` unsent, #147 polish), whenever they entered: they used the room as soon
     *    as they were counted, so an order that entered after this one but was settled before its decision counts too
     *    (the cap is exact: the bundle and the cap, never one confirmation more);
     *  - those not decided yet (their confirmation not started yet, or counted before this rule) that entered Trik
     *    before it (by `counted_at`, then order id).
     * Held-back orders and the undecided ones that entered after it don't count, so two orders at the boundary can't
     * both be held back while the cap has room. An order that isn't on the meter (the store's history) is decided after
     * every undecided order.
     *
     * The insert is `on conflict do nothing` (follow-up 2026-12-22: the former no-op `do update` wrote a new row version
     * of an already counted order on every decision). An order already counted is found by a plain read in the same
     * statement. Only when that read can't see it (another worker counted it after this statement's snapshot, or the
     * order is the store's history) is the count asked again in a statement of its own, with a fresh snapshot: the
     * result is the same as the locking upsert's, and the common path stays one statement.
     */
    public function recordAndCountBefore(string $orderId, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $workspaceId = $this->tenant->require();
        /** @var object{n: int|string, found: bool}|null $row */
        $row = DB::selectOne(
            'with ins as ('.self::insertSql('o.id = ?').' on conflict do nothing returning counted_at),'
            .' own as (select counted_at from ins union all select counted_at from billing_usage where workspace_id = ? and order_id = ?)'
            .' select count(*) as n, exists (select 1 from own) as found from billing_usage u'
            .' where u.workspace_id = ? and u.counted_at >= ? and u.counted_at < ? and u.order_id <> ?'
            ." and (u.gate in ('allowed', 'unsent') or (u.gate is null and (not exists (select 1 from own)"
            .' or (u.counted_at, u.order_id) < ((select min(counted_at) from own), ?::uuid))))',
            [$workspaceId, $orderId, self::historyDays(), $workspaceId, $orderId, $workspaceId, $from, $to, $orderId, $orderId],
        );
        if ($row !== null && $row->found) {
            return (int) $row->n;
        }

        // not visible to the statement's snapshot: read again (a new statement, a new snapshot)
        $own = DB::table('billing_usage')->where('workspace_id', $workspaceId)->where('order_id', $orderId)->value('counted_at');

        return (int) DB::scalar(
            'select count(*) from billing_usage u'
            .' where u.workspace_id = ? and u.counted_at >= ? and u.counted_at < ? and u.order_id <> ?'
            ." and (u.gate in ('allowed', 'unsent') or (u.gate is null and (?::timestamptz is null"
            .' or (u.counted_at, u.order_id) < (?::timestamptz, ?::uuid))))',
            [$workspaceId, $from, $to, $orderId, $own, $own, $orderId],
        );
    }

    /**
     * Writes the overage decision for an order on the meter (no-op when the order isn't on it, or already carries the
     * same decision: a redelivery writes no new row version). Under the row lock.
     */
    public function decide(string $orderId, bool $blocked): void
    {
        $gate = $blocked ? 'blocked' : 'allowed';
        DB::table('billing_usage')->where('workspace_id', $this->tenant->require())->where('order_id', $orderId)
            ->where(fn ($q) => $q->whereNull('gate')->orWhere('gate', '<>', $gate))
            ->update(['gate' => $gate]);
    }

    /**
     * An order the confirmation engine didn't send for confirmation (not COD, the engine off, a blocked customer, an old
     * order...): marked `unsent` so the overage decisions count it from now on, whenever it entered (#147 polish). Only an
     * undecided order is marked (a decision is never overwritten); no-op when the order isn't on the meter. No lock: a
     * decision that runs before the mark counts the order as undecided (by when it entered).
     */
    public function markUnsent(string $orderId): void
    {
        DB::table('billing_usage')->where('workspace_id', $this->tenant->require())->where('order_id', $orderId)
            ->whereNull('gate')->update(['gate' => 'unsent']);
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
        return DB::affectingStatement(self::insertSql($where).' on conflict do nothing', [$this->tenant->require(), ...$bindings, self::historyDays()]);
    }

    /** The meter's insert of the orders matching $where (bindings: the workspace, $where's, the history days), without its conflict clause. */
    private static function insertSql(string $where): string
    {
        return 'insert into billing_usage (workspace_id, order_id, counted_at)'
            .' select o.workspace_id, o.id, o.created_at from orders_orders o'
            ." where o.workspace_id = ? and {$where}"
            .' and (o.placed_at is null or o.placed_at >= o.created_at - make_interval(days => ?))';
    }

    private static function historyDays(): int
    {
        return max(0, (int) config('billing.meter.history_days', 7));
    }
}
