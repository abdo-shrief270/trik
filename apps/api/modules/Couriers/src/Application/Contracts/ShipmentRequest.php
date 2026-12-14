<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

/** What a courier needs to book a shipment for an order. Money in minor units. */
final readonly class ShipmentRequest
{
    /** @param array<string, string|null> $address the structured address (Address::toArray) */
    public function __construct(
        public string $reference,
        public string $customerName,
        public string $customerPhone,
        public array $address,
        public int $codAmount,
        public string $currency,
        public int $pieces,
    ) {}
}
