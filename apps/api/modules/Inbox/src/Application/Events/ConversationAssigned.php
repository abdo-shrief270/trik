<?php

declare(strict_types=1);

namespace Modules\Inbox\Application\Events;

/**
 * A conversation's assignee or team changed (a person or the automatic assignment). Dispatched inside the transaction
 * that changed it, so the timeline (Team) is written with it.
 */
final readonly class ConversationAssigned
{
    public function __construct(
        public string $workspaceId,
        public string $conversationId,
        public ?string $assigneeId,
        public ?string $previousAssigneeId,
        public ?string $teamId,
        public ?string $previousTeamId,
        /** `person` or `auto` */
        public string $source,
        public ?string $actorId,
        /** why the automatic assignment ran: `new`, `reopened`, `team`, `agent_offline`; null for a person */
        public ?string $reason = null,
    ) {}
}
