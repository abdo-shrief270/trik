<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

/** What a courier answers to a booking: its tracking number and link, and the waybill and label when it makes them. */
final readonly class BookedShipment
{
    public function __construct(
        public string $trackingNumber,
        public ?string $trackingUrl = null,
        /** the courier's waybill (AWB) number when it differs from the tracking number */
        public ?string $waybill = null,
        /** the label as PDF bytes, when the courier returns one with the booking */
        public ?string $label = null,
    ) {}
}
