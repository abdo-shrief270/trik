<?php

declare(strict_types=1);

namespace Modules\Inbox\Application\Events;

/**
 * Customers wrote in: one event per logged batch, after the batch is committed, inside the workspace. Team routes
 * them (assignment, welcome and away messages, response targets) on the queue.
 */
final readonly class CustomersWrote
{
    /** @param list<CustomerWrote> $conversations */
    public function __construct(public string $workspaceId, public array $conversations) {}
}
