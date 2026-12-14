<?php

declare(strict_types=1);

namespace Modules\Orders\Application\Events;

/**
 * A person approved or rejected a customer's change request (#111), after commit. The confirmation engine listens: it
 * tells the customer and, for an order still waiting for confirmation, asks them to confirm the new version.
 */
final readonly class OrderChangeDecided
{
    public function __construct(
        public string $workspaceId,
        public string $orderId,
        public string $requestId,
        public bool $approved,
        public bool $notify,
        public ?string $actorId,
    ) {}
}
