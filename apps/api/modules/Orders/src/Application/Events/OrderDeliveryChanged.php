<?php

declare(strict_types=1);

namespace Modules\Orders\Application\Events;

use Modules\Orders\Domain\DeliveryStatus;

/**
 * A shipped order moved on (#113): a courier's tracking update, the store's fulfilment, or a person moving the order to
 * shipped / delivered / returned. Published after the change; shipping notifications and review requests listen.
 */
final readonly class OrderDeliveryChanged
{
    public function __construct(
        public string $workspaceId,
        public string $orderId,
        public DeliveryStatus $status,
        // who said so: "courier:<provider>", a store ("shopify"…), or "agent"
        public string $by,
        // the teammate who moved it; null: a courier or a store
        public ?string $actorId = null,
    ) {}
}
