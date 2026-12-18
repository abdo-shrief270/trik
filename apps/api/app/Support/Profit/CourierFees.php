<?php

declare(strict_types=1);

namespace App\Support\Profit;

/**
 * What the courier charged for each order's parcel (shipping and cash collection), in minor units of `currency` (null:
 * the order's own currency), for the profit of an order (#220). Read inside the active workspace. An order without a
 * known fee is left out of the answer (the profit then uses the seller's shipping cost).
 *
 * Implemented by the Couriers module from imported settlements (`SettledCourierFees`, #202); the Profit module's
 * NoCourierFees is the fallback when Couriers isn't loaded.
 */
interface CourierFees
{
    /**
     * @param  list<string>  $orderIds
     * @return array<string, array{fee: int, currency: string|null}> order id => fee
     */
    public function forOrders(array $orderIds): array;
}
