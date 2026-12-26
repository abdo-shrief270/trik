<?php

declare(strict_types=1);

namespace Modules\Inbox\Application\Events;

/**
 * Customers wrote in: one event per logged batch, once all of it is stored, inside the workspace. Team routes
 * them (assignment, welcome and away messages, response targets) on the queue.
 *
 * With the Redis queue the batch's transaction is still open (BatchJobs), so a listener queues a job and does nothing that others would see before
 * the commit; what it queues is stored with the batch. With `sync` it comes after the commit.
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
