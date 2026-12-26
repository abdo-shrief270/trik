<?php

declare(strict_types=1);

namespace Modules\Orders\Application\Events;

/** The store has the items a person or the customer changed in Trik (#111, #116), after commit. */
final readonly class OrderItemsSynced
{
    public function __construct(public string $workspaceId, public string $orderId) {}
}
