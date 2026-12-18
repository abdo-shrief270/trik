<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\FailOnException;
use Modules\Couriers\Application\Shipments;

/** The polling fallback (#202): reads a shipment's tracking from its courier (couriers:tick). */
final class PollShipment implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $shipmentId) {}

    public int $uniqueFor = 900;

    public function uniqueId(): string
    {
        return $this->shipmentId;
    }

    /** @return list<object> a credential no key reads fails the job once, never a retry loop */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(Shipments $shipments): void
    {
        $shipments->poll($this->shipmentId);
    }
}
