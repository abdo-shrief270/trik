<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

use DateTimeImmutable;

/** One shipment in a settlement report. Money in minor units. */
final readonly class SettlementLine
{
    public function __construct(
        public string $trackingNumber,
        public int $codCollected,
        public int $fees,
        public ?DateTimeImmutable $settledOn = null,
    ) {}
}
