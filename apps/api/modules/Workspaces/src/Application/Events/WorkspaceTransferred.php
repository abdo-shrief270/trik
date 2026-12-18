<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application\Events;

/**
 * A workspace moved to another organization (#373), published after the catalog commit. With `memberships: remove` the
 * previous owners must keep no way in: Developer revokes the workspace's API keys and switches off its webhooks.
 */
final readonly class WorkspaceTransferred
{
    public function __construct(
        public string $workspaceId,
        public string $fromOrganizationId,
        public string $toOrganizationId,
        // 'keep' or 'remove'
        public string $memberships,
        public string $actorId,
    ) {}
}
