<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Jobs;

use DateTimeImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Couriers\Application\Contracts\TrackingUpdate;
use Modules\Couriers\Application\Shipments;
use Modules\Orders\Domain\DeliveryStatus;

/** A courier's tracking event (#113), applied inside the shipment's workspace, off the webhook request. */
final class ApplyTrackingUpdate implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(
        public readonly string $provider,
        public readonly string $trackingNumber,
        public readonly string $eventId,
        public readonly string $rawStatus,
        public readonly ?string $status,
        public readonly string $occurredAt,
    ) {}

    public function handle(Shipments $shipments): void
    {
        $shipments->track($this->provider, new TrackingUpdate(
            $this->trackingNumber, $this->eventId, $this->rawStatus,
            $this->status === null ? null : DeliveryStatus::from($this->status),
            new DateTimeImmutable($this->occurredAt),
        ));
    }
}
