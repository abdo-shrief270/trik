<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Profit\CourierFees;
use Illuminate\Support\Facades\DB;

/**
 * The courier's fee for each order's parcel, from imported settlements (#202), for the true profit (#220). In the
 * settlement's currency; an order whose shipment isn't settled yet is left out (its profit uses the seller's shipping
 * cost). Active workspace only; one query per 5,000 orders.
 */
final class SettledCourierFees implements CourierFees
{
    public function forOrders(array $orderIds): array
    {
        $out = [];
        foreach (array_chunk($orderIds, 5000) as $chunk) {
            foreach (DB::select(
                'select s.order_id, s.fees, st.currency from couriers_shipments s left join couriers_settlements st on st.id = s.settlement_id
                 where s.order_id = any(?::uuid[]) and s.fees is not null',
                ['{'.implode(',', $chunk).'}'],
            ) as $r) {
                $out[(string) $r->order_id] = ['fee' => max(0, (int) $r->fees), 'currency' => is_string($r->currency) && trim($r->currency) !== '' ? trim($r->currency) : null];
            }
        }

        return $out;
    }
}
