<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Customer value (#74) for other modules (the contact profile, risk flags, the inbox): one aggregate query for any number
 * of contacts, on orders_orders_contact_idx, inside the active workspace.
 */
final class CustomerValues
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function forContact(string $contactId): CustomerValue
    {
        return $this->forContacts([$contactId])[$contactId] ?? new CustomerValue;
    }

    /**
     * @param  list<string>  $contactIds
     * @return array<string, CustomerValue> contact id => value (contacts without orders are left out)
     */
    public function forContacts(array $contactIds): array
    {
        $ids = array_values(array_unique(array_filter($contactIds, fn (string $id): bool => Str::isUuid($id))));
        if ($ids === []) {
            return [];
        }

        $rows = DB::select(<<<'SQL'
            select contact_id,
                   count(*) as orders,
                   count(*) filter (where status not in ('delivered', 'returned', 'cancelled')) as open,
                   count(*) filter (where status = 'delivered') as delivered,
                   count(*) filter (where status = 'returned' and delivered_at is not null) as returned,
                   count(*) filter (where status = 'returned' and delivered_at is null) as refused,
                   count(*) filter (where status = 'cancelled') as cancelled,
                   coalesce(sum(total) filter (where status <> 'cancelled'), 0) as orders_value,
                   coalesce(sum(total) filter (where status = 'delivered'), 0) as delivered_value,
                   coalesce(sum(total) filter (where status = 'returned' and delivered_at is not null), 0) as returned_value,
                   coalesce(sum(total) filter (where status = 'returned' and delivered_at is null), 0) as refused_value,
                   (array_agg(currency order by placed_at desc))[1] as currency,
                   min(placed_at) as first_order_at,
                   max(placed_at) as last_order_at,
                   max(risk_score) filter (where status not in ('delivered', 'returned', 'cancelled')) as risk_score,
                   (array_agg(id order by risk_score desc nulls last, placed_at desc)
                       filter (where status not in ('delivered', 'returned', 'cancelled') and risk_score is not null))[1] as risk_order_id
              from orders_orders
             where workspace_id = ?::uuid and contact_id = any(?::uuid[])
             group by contact_id
            SQL, [$this->tenant->require(), '{'.implode(',', $ids).'}']);

        $out = [];
        foreach ($rows as $row) {
            $r = get_object_vars($row);
            $out[(string) $r['contact_id']] = new CustomerValue(
                orders: (int) $r['orders'],
                open: (int) $r['open'],
                delivered: (int) $r['delivered'],
                returned: (int) $r['returned'],
                refused: (int) $r['refused'],
                cancelled: (int) $r['cancelled'],
                ordersValue: (int) $r['orders_value'],
                deliveredValue: (int) $r['delivered_value'],
                returnedValue: (int) $r['returned_value'],
                refusedValue: (int) $r['refused_value'],
                currency: isset($r['currency']) ? (string) $r['currency'] : null,
                firstOrderAt: isset($r['first_order_at']) ? CarbonImmutable::parse((string) $r['first_order_at'])->utc() : null,
                lastOrderAt: isset($r['last_order_at']) ? CarbonImmutable::parse((string) $r['last_order_at'])->utc() : null,
                riskiestOpenOrderId: isset($r['risk_order_id']) ? (string) $r['risk_order_id'] : null,
                riskiestOpenScore: isset($r['risk_score']) ? (int) $r['risk_score'] : null,
            );
        }

        return $out;
    }
}
