<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

/**
 * What a courier needs to book a shipment (or a return pickup) for an order. Money in minor units. `idempotencyKey` is
 * the same on every retry of one booking (Shipments keeps it on the shipment): a connector sends it where its courier
 * takes one, so a retry after a timeout returns the parcel already booked instead of a second one.
 */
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
        public ?string $description = null,
        public ?string $notes = null,
        public ?string $idempotencyKey = null,
    ) {}
}
