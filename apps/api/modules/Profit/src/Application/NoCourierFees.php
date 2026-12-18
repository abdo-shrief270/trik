<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use App\Support\Profit\CourierFees;

/** The fallback when no module reports courier fees: every order uses the seller's shipping cost. */
final class NoCourierFees implements CourierFees
{
    public function forOrders(array $orderIds): array
    {
        return [];
    }
}
