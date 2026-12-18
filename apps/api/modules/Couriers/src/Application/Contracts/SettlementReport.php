<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

use DateTimeImmutable;

/** A courier's settlement: the cash it collected on delivery and its fees, per shipment. Money in minor units. */
final readonly class SettlementReport
{
    /** @param list<SettlementLine> $lines */
    public function __construct(
        public string $reference,
        public ?DateTimeImmutable $settledOn,
        public string $currency,
        public array $lines,
    ) {}
}
