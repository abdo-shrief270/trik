<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use App\Support\Profit\CourierFees;

/** No courier reports its fees yet (#202 not on main): every order uses the seller's shipping cost. */
final class NoCourierFees implements CourierFees
{
    public function forOrders(array $orderIds): array
    {
        return [];
    }
}
