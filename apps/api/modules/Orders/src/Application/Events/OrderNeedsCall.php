<?php

declare(strict_types=1);

namespace Modules\Orders\Application\Events;

/** Confirming an order needs a person (no reply, a hold, a change…): it joined "needs a call". Published after commit. */
final readonly class OrderNeedsCall
{
    public function __construct(
        public string $workspaceId,
        public string $orderId,
        public string $reason,
        // the teammate who asked for the call (bulk "add to call queue"); null: Trik
        public ?string $actorId = null,
    ) {}
}
