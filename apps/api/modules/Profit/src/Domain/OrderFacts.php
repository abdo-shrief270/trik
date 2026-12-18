<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/** What the profit formula needs to know about one order; amounts in the workspace's currency (minor units). */
final readonly class OrderFacts
{
    public function __construct(
        public string $status,
        public string $paymentMethod,
        public int $total,
        public int $codAmount,
        // the items' cost at the order's date (the costs that are known)
        public int $productCost,
        // false when an item has no SKU or no cost in effect on the order's day
        public bool $productCostKnown,
        // the courier's actual fee for the parcel (shipping and collection), when known
        public ?int $courierFee = null,
        // this order's share of the day's message costs and ad spend (allocated before)
        public int $messageCost = 0,
        public int $adCost = 0,
        // false when an amount could not be converted (no stored exchange rate)
        public bool $converted = true,
    ) {}
}
