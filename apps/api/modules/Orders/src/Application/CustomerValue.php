<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use Carbon\CarbonImmutable;

/**
 * A customer's orders with this seller (#74), as numbers. Money in minor units (piastres). `refused`: returned without
 * ever being delivered (refused at the door); `returned`: returned after delivery; `open`: not finished yet.
 */
final readonly class CustomerValue
{
    public function __construct(
        public int $orders = 0,
        public int $open = 0,
        public int $delivered = 0,
        public int $returned = 0,
        public int $refused = 0,
        public int $cancelled = 0,
        public int $ordersValue = 0,
        public int $deliveredValue = 0,
        public int $returnedValue = 0,
        public int $refusedValue = 0,
        public ?string $currency = null,
        public ?CarbonImmutable $firstOrderAt = null,
        public ?CarbonImmutable $lastOrderAt = null,
        public ?string $riskiestOpenOrderId = null,
        public ?int $riskiestOpenScore = null,
    ) {}

    /** Orders that reached the customer's door: delivered, returned after delivery, or refused. */
    public function finished(): int
    {
        return $this->delivered + $this->returned + $this->refused;
    }

    public function averageOrderValue(): ?int
    {
        return $this->delivered > 0 ? (int) round($this->deliveredValue / $this->delivered) : null;
    }

    public function deliverySuccessRate(): ?float
    {
        return $this->finished() > 0 ? round($this->delivered / $this->finished(), 3) : null;
    }

    public function refusalRate(): ?float
    {
        return $this->finished() > 0 ? round($this->refused / $this->finished(), 3) : null;
    }
}
