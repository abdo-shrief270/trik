<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

/**
 * One plan of the catalogue (config `billing.plans`). Money in piastres. Plans differ by price, the monthly bundle of
 * processed orders (ADR 0007), the price of each order past it, people and WhatsApp numbers.
 */
final readonly class Plan
{
    public function __construct(
        public string $key,
        public string $name,
        public int $monthlyPrice,
        public int $includedOrders,
        public int $overagePrice,
        public int $seats,
        public int $numbers,
        public int $annualDiscountPercent,
    ) {}

    /** The price of one term: a month, or twelve months less the annual discount (rounded down to the piastre). */
    public function price(Interval $interval): int
    {
        return $interval === Interval::Year
            ? intdiv($this->monthlyPrice * 12 * (100 - $this->annualDiscountPercent), 100)
            : $this->monthlyPrice;
    }
}
