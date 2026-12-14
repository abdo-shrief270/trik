<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

use DateTimeImmutable;
use Modules\Orders\Domain\DeliveryStatus;

/** One tracking event from a courier, normalised. `status` is null for statuses that change nothing (e.g. "label created"). */
final readonly class TrackingUpdate
{
    public function __construct(
        public string $trackingNumber,
        public string $eventId,
        public string $rawStatus,
        public ?DeliveryStatus $status,
        public DateTimeImmutable $occurredAt,
    ) {}
}
