<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Tenancy\TenantContext;

/**
 * Customer value (#74) and refusal history (#79) as SQL conditions on a list of contacts (the contacts list and its
 * export, #555). Each is `in` an uncorrelated set computed once from the workspace's orders (grouped by customer):
 * a semi join or a hashed subplan, one pass over the orders whatever the page walks. Never correlated: a correlated
 * aggregate, and an anti join over the grouped set (which re-ran the aggregate per contact while the statistics were
 * stale), took minutes on 50,000 contacts. Nothing is stored twice. The rules are
 * CustomerValue's, ValueTier's and CustomerRiskRule's, written in SQL; a test keeps both in step.
 */
final class CustomerValueFilters
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * Contacts in this value tier (`new`, `regular`, `vip`), from their delivered orders. `new` includes customers
     * who never ordered.
     *
     * @param  string  $contact  the SQL column holding the contact id
     * @return array{0: string, 1: list<mixed>}
     */
    public function tier(string $tier, string $contact, int $regularOrders, int $vipOrders, int $vipValue): array
    {
        $vip = '(count(*) >= ? or (?::bigint > 0 and coalesce(sum(o.total), 0) >= ?))';
        $vipBindings = [max(1, $vipOrders), $vipValue, $vipValue];
        [$having, $bindings, $not] = match ($tier) {
            'vip' => [$vip, $vipBindings, ''],
            'regular' => ["not {$vip} and count(*) >= ?", [...$vipBindings, max(1, $regularOrders)], ''],
            default => ["{$vip} or count(*) >= ?", [...$vipBindings, max(1, $regularOrders)], 'not '], // neither
        };

        $set = "{$contact} in (select o.contact_id from orders_orders o where o.workspace_id = ?::uuid and o.status = 'delivered' group by o.contact_id having {$having})";

        // `not coalesce(…)`, not `not in`: Postgres turns a top-level `not in` into an anti join, and with the
        // statistics of an import not analysed yet it re-ran the aggregate for every contact; inside an expression it
        // stays a subplan run once (hashed)
        return [$not === '' ? $set : "not coalesce({$set}, false)", [$this->tenant->require(), ...$bindings]];
    }

    /**
     * Contacts flagged for refusing at the door (CustomerRiskRule::refusals).
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function refusals(string $contact, int $minRefused, float $rate, int $minFinished): array
    {
        $refused = "count(*) filter (where o.status = 'returned' and o.delivered_at is null)";

        return ["{$contact} in (select o.contact_id from orders_orders o where o.workspace_id = ?::uuid and o.status in ('delivered', 'returned')"
            ." group by o.contact_id having {$refused} > 0 and ({$refused} >= ? or (count(*) >= ? and round({$refused}::numeric / count(*), 3) >= ?)))",
            [$this->tenant->require(), max(1, $minRefused), max(1, $minFinished), $rate]];
    }

    /**
     * Contacts with an open order scored at or above the threshold (`high_risk_order`).
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function riskyOpenOrder(string $contact, int $threshold): array
    {
        return ["exists (select 1 from orders_orders o where o.workspace_id = ?::uuid and o.contact_id = {$contact}"
            ." and o.status not in ('delivered', 'returned', 'cancelled') and o.risk_score >= ?)", [$this->tenant->require(), $threshold]];
    }
}
