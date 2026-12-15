<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Events;

/**
 * Outgoing messages (conversation messages and broadcast sends) moved to delivered (or straight to read) in one
 * webhook batch: each message once, the first time. For the cost meter (MessageCosts).
 *
 * Dispatched INSIDE the batch's transaction, like MessagesLogged: listeners must be synchronous and set-based (a
 * fixed number of queries per batch, whatever its size) and leave anything slow to DB::afterCommit() or the queue.
 */
final readonly class MessagesDelivered
{
    /** @param list<DeliveredMessage> $messages */
    public function __construct(public string $workspaceId, public array $messages) {}
}
