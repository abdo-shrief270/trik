<?php

declare(strict_types=1);

namespace Modules\Orders\Application\Events;

/** An order's deposit arrived (a gateway, or a transfer the team recorded; #191). Published after commit. */
final readonly class OrderDepositPaid
{
    public function __construct(
        public string $workspaceId,
        public string $orderId,
        public int $amount,
        public string $currency,
        // the teammate who recorded it; null: the gateway
        public ?string $actorId,
    ) {}
}
