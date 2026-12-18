<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Tenancy\TenantContext;
use InvalidArgumentException;

/**
 * Order history as SQL conditions on a contact id column, for dynamic segments (#75, #124: Contacts' SegmentCompiler).
 * Each condition comes in two forms:
 *  - **set** (counting a whole workspace, a page of members): `[not] in` an uncorrelated set computed once from the
 *    workspace's orders and kept a hashed subplan (CustomerValueFilters::once(): never a join, never per contact);
 *  - **per row** (a chunk of up to a few thousand ids, one contact): a correlated lookup on orders_orders_contact_idx,
 *    so checking 1,000 campaign recipients never aggregates the whole workspace again.
 * An aggregate condition that holds for a customer with no orders (`count < 2`, `value <= 0`) is written as the
 * complement of the contacts it fails for, so customers who never ordered are counted. Values are always bindings;
 * the operators come from a fixed list.
 */
final class CustomerSegmentConditions
{
    private const array OPS = ['eq' => '=', 'neq' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];

    private const array AGGREGATES = [
        // field => [orders counted, aggregate]
        'orders.count' => ["o.status <> 'cancelled'", 'count(*)'],
        'orders.delivered_count' => ["o.status = 'delivered'", 'count(*)'],
        'orders.total_value' => ["o.status <> 'cancelled'", 'coalesce(sum(o.total), 0)'],
        'orders.delivered_value' => ["o.status = 'delivered'", 'coalesce(sum(o.total), 0)'],
    ];

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * `orders.count`, `orders.delivered_count`, `orders.total_value`, `orders.delivered_value` compared with an integer.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function aggregate(string $field, string $op, int $value, string $contact, bool $perRow): array
    {
        [$where, $agg] = self::AGGREGATES[$field] ?? throw new InvalidArgumentException("Unknown aggregate {$field}.");
        $cmp = self::OPS[$op] ?? throw new InvalidArgumentException("Unknown op {$op}.");
        $ws = $this->tenant->require();

        if ($perRow) {
            // no orders: count(*) is 0 and the coalesced sum 0, so the comparison holds or not exactly like the set form
            return ["(select {$agg} from orders_orders o where o.workspace_id = ?::uuid and o.contact_id = {$contact} and {$where}) {$cmp} ?", [$ws, $value]];
        }
        $holdsForNone = match ($op) {
            'eq' => $value === 0, 'neq' => $value !== 0, 'gt' => $value < 0, 'gte' => $value <= 0, 'lt' => $value > 0, default => $value >= 0,
        };
        $set = "select o.contact_id from orders_orders o where o.workspace_id = ?::uuid and {$where} group by o.contact_id having ";

        return $holdsForNone
            ? [CustomerValueFilters::once("{$contact} in ({$set}not ({$agg} {$cmp} ?))", true), [$ws, $value]]
            : [CustomerValueFilters::once("{$contact} in ({$set}{$agg} {$cmp} ?)"), [$ws, $value]];
    }

    /**
     * `orders.last_order`: an order (not cancelled) in the last `$days` days (`within_days`), or orders but none in the
     * last `$days` days (`before_days`: "no order in 60 days"; never ordered is `orders.count eq 0`).
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function lastOrder(string $op, int $days, string $contact, bool $perRow): array
    {
        $ws = $this->tenant->require();
        $since = 'now() - make_interval(days => ?)';
        if ($op === 'within_days') {
            return $perRow
                ? ["exists (select 1 from orders_orders o where o.workspace_id = ?::uuid and o.contact_id = {$contact} and o.status <> 'cancelled' and o.placed_at >= {$since})", [$ws, $days]]
                : [CustomerValueFilters::once("{$contact} in (select o.contact_id from orders_orders o where o.workspace_id = ?::uuid and o.status <> 'cancelled' and o.placed_at >= {$since})"), [$ws, $days]];
        }

        return $perRow
            ? ["(select max(o.placed_at) from orders_orders o where o.workspace_id = ?::uuid and o.contact_id = {$contact} and o.status <> 'cancelled') < {$since}", [$ws, $days]]
            : [CustomerValueFilters::once("{$contact} in (select o.contact_id from orders_orders o where o.workspace_id = ?::uuid and o.status <> 'cancelled' group by o.contact_id having max(o.placed_at) < {$since})"), [$ws, $days]];
    }

    /**
     * `orders.product`: bought (an order not cancelled with an item whose SKU is the value, or whose title is, case
     * aside) or never bought it.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function product(string $op, string $product, string $contact, bool $perRow): array
    {
        $ws = $this->tenant->require();
        $match = "o.status <> 'cancelled' and (lower(i.sku) = lower(?) or lower(i.title) = lower(?))";
        $bindings = [$ws, $ws, $product, $product];
        $sql = $perRow
            ? "exists (select 1 from orders_orders o join orders_items i on i.order_id = o.id where o.workspace_id = ?::uuid and i.workspace_id = ?::uuid and o.contact_id = {$contact} and {$match})"
            : CustomerValueFilters::once("{$contact} in (select o.contact_id from orders_orders o join orders_items i on i.order_id = o.id where o.workspace_id = ?::uuid and i.workspace_id = ?::uuid and {$match})");

        return [$op === 'bought' ? $sql : "not {$sql}", $bindings];
    }

    /**
     * `orders.governorate`: an order (not cancelled) delivered to one of these governorates (Addresses\Domain\Governorate
     * codes as addresses store them: `C`, `ALX`…, checked by the caller), or none to any of them.
     *
     * @param  list<string>  $codes
     * @return array{0: string, 1: list<mixed>}
     */
    public function governorate(string $op, array $codes, string $contact, bool $perRow): array
    {
        $codes = array_values(array_filter($codes, fn (string $c): bool => preg_match('/^[A-Z]{1,3}$/', $c) === 1));
        $list = '{'.implode(',', $codes).'}'; // a text[] literal of validated codes, still passed as a binding
        $ws = $this->tenant->require();
        $sql = $perRow
            ? "exists (select 1 from orders_orders o where o.workspace_id = ?::uuid and o.contact_id = {$contact} and o.status <> 'cancelled' and o.address->>'governorate' = any(?::text[]))"
            : CustomerValueFilters::once("{$contact} in (select o.contact_id from orders_orders o where o.workspace_id = ?::uuid and o.status <> 'cancelled' and o.address->>'governorate' = any(?::text[]))");

        return [$op === 'in' ? $sql : "not {$sql}", [$ws, $list]];
    }

    /**
     * The value tier (ValueTier's rule, as CustomerValueFilters::tier): the contact's tier is one of `$tiers`.
     *
     * @param  list<string>  $tiers
     * @return array{0: string, 1: list<mixed>}
     */
    public function tierIn(array $tiers, string $contact, bool $perRow, int $regularOrders, int $vipOrders, int $vipValue): array
    {
        $tiers = array_values(array_intersect(['new', 'regular', 'vip'], $tiers));
        if ($tiers === []) {
            return ['false', []];
        }
        if ($perRow) {
            $placeholders = implode(', ', array_fill(0, count($tiers), '?'));

            return ['(select case when count(*) >= ? or (?::bigint > 0 and coalesce(sum(o.total), 0) >= ?) then \'vip\' when count(*) >= ? then \'regular\' else \'new\' end'
                ." from orders_orders o where o.workspace_id = ?::uuid and o.contact_id = {$contact} and o.status = 'delivered') in ({$placeholders})",
                [max(1, $vipOrders), $vipValue, $vipValue, max(1, $regularOrders), $this->tenant->require(), ...$tiers]];
        }
        $filters = new CustomerValueFilters($this->tenant);
        $parts = array_map(fn (string $t): array => $filters->tier($t, $contact, $regularOrders, $vipOrders, $vipValue), $tiers);

        return ['('.implode(' or ', array_column($parts, 0)).')', array_merge(...array_column($parts, 1))];
    }

    /**
     * The `refusals` risk flag (CustomerRiskRule::refusals), per row.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function refusals(string $contact, bool $perRow, int $minRefused, float $rate, int $minFinished): array
    {
        if (! $perRow) {
            return (new CustomerValueFilters($this->tenant))->refusals($contact, $minRefused, $rate, $minFinished);
        }
        $refused = "count(*) filter (where o.status = 'returned' and o.delivered_at is null)";

        return ["coalesce((select {$refused} > 0 and ({$refused} >= ? or (count(*) >= ? and round({$refused}::numeric / nullif(count(*), 0), 3) >= ?))"
            ." from orders_orders o where o.workspace_id = ?::uuid and o.contact_id = {$contact} and o.status in ('delivered', 'returned')), false)",
            [max(1, $minRefused), max(1, $minFinished), $rate, $this->tenant->require()]];
    }
}
