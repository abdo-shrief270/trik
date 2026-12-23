<?php

declare(strict_types=1);

namespace Modules\Inbox\Application\Events;

/**
 * Teammates were mentioned in an internal note (#62), new ones only (an edit that adds people names just those).
 * Dispatched inside the transaction that wrote the mentions, so a listener's rows commit with them (Notifications).
 */
final readonly class MentionsCreated
{
    /** @param list<string> $userIds */
    public function __construct(
        public string $workspaceId,
        public string $conversationId,
        public string $noteId,
        public string $authorId,
        public array $userIds,
    ) {}
}
