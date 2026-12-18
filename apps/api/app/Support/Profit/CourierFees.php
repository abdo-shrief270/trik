<?php

declare(strict_types=1);

namespace App\Support\Profit;

/**
 * What the courier charged for each order's parcel (shipping and cash collection), in the order's currency's minor unit,
 * for the profit of an order (#220). Read inside the active workspace. An order without a known fee is left out of the
 * answer (the profit then uses the seller's shipping cost).
 *
 * Bound to the Profit module's NoCourierFees (always empty) until the couriers' settlements (#202, PR #577,
 * `couriers_shipments.fees`) land on main: the Couriers module then binds its own implementation.
 */
interface CourierFees
{
    /**
     * @param  list<string>  $orderIds
     * @return array<string, int> order id => fee
     */
    public function forOrders(array $orderIds): array;
}
