<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/**
 * The seller's cost assumptions, in the workspace's currency (minor units). Null means "not entered": the cost counts
 * as 0 and the order's profit is shown as estimated.
 */
final readonly class CostSettings
{
    public function __construct(
        // the courier's charge for one parcel, when the courier's own fee isn't known
        public ?int $shippingCost = null,
        // the return leg of a refused parcel; null: the same as the outbound shipping (both ways)
        public ?int $returnCost = null,
        // the cash-collection fee on delivered cash-on-delivery orders: basis points of the amount collected, plus fixed
        public ?int $codFeeBps = null,
        public ?int $codFeeFixed = null,
        // the payment gateway's fee on prepaid orders, in basis points of the total
        public ?int $paymentFeeBps = null,
        public bool $includeMessageCosts = true,
    ) {}
}
