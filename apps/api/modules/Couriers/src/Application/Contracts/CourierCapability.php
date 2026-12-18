<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

/** What a courier connector can do beyond booking and webhooks. Calls outside its capabilities throw UnsupportedByCourier. */
enum CourierCapability: string
{
    /** its own label (PDF) per shipment; otherwise Trik prints one */
    case Labels = 'labels';
    /** one PDF for many shipments */
    case BulkLabels = 'bulk_labels';
    /** tracking can be read on demand: the polling fallback when webhooks are late */
    case Polling = 'polling';
    /** a new delivery day after a failed attempt (delivery rescue) */
    case Reschedule = 'reschedule';
    /** a corrected address for a shipment on its way (delivery rescue) */
    case AddressUpdate = 'address_update';
    /** a pickup from the customer for a return or an exchange */
    case ReturnPickup = 'return_pickup';
    /** settlement reports (COD collected, fees) read from the courier's API */
    case Settlements = 'settlements';
}
