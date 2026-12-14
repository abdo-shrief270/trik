<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Couriers\Application\CustomerUpdates;
use Modules\Orders\Domain\DeliveryStatus;

/** Tells the customer where their order is (#113), once per (order, status). */
final class SendShippingUpdate implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $uniqueFor = 300;

    public function __construct(public readonly string $orderId, public readonly string $status) {}

    public function uniqueId(): string
    {
        return $this->orderId.':'.$this->status;
    }

    public function handle(CustomerUpdates $updates): void
    {
        $updates->sendUpdate($this->orderId, DeliveryStatus::from($this->status));
    }
}
