<?php

declare(strict_types=1);

namespace Modules\Inbox\Application\Events;

/**
 * People wrote on Messenger, Instagram or the website chat, in conversations that belong to someone: one event per logged
 * batch, after commit, inside the workspace (CustomersWrote is WhatsApp's: routing, automations and AI listen to it).
 */
final readonly class AssignedCustomersWrote
{
    /** @param array<string, string> $assignees conversation id => the teammate it belongs to */
    public function __construct(public string $workspaceId, public array $assignees) {}
}
