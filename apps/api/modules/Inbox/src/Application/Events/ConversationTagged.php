<?php

declare(strict_types=1);

namespace Modules\Inbox\Application\Events;

/**
 * Tags were added to a conversation (after commit, inside the workspace): Automations' "contact tagged" trigger.
 * `origin` is `automation` when an automation's step added them: automations never start other automations.
 */
final readonly class ConversationTagged
{
    /** @param list<string> $tagIds the tags added (not the ones it already had) */
    public function __construct(public string $workspaceId, public string $conversationId, public array $tagIds, public ?string $origin = null) {}
}
