<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

final readonly class BookedShipment
{
    public function __construct(public string $trackingNumber, public ?string $trackingUrl = null) {}
}
