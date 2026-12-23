<?php

declare(strict_types=1);

namespace Modules\Inbox\Application\Events;

/**
 * Customers wrote in: one event per logged batch, after the batch is committed, inside the workspace. Team routes
 * them (assignment, welcome and away messages, response targets) on the queue.
 */
final readonly class CustomersWrote
{
    /**
     * @param  list<CustomerWrote>  $conversations
     * @param  array<string, string>  $assignees  conversation id => whose it was as the message was logged (before any automatic
     *                                            assignment); here, not on CustomerWrote: those are serialized into jobs a
     *                                            worker of the release before may still run
     */
    public function __construct(public string $workspaceId, public array $conversations, public array $assignees = []) {}
}
