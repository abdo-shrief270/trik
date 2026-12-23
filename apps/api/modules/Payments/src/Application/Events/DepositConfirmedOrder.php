<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Events;

/** A deposit was all an order waited for: paying it confirmed the order (published once, after commit). The confirmation engine tells the customer. */
final readonly class DepositConfirmedOrder
{
    public function __construct(public string $workspaceId, public string $orderId, public string $depositId) {}
}
