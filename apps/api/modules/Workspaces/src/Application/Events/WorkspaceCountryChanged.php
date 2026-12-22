<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application\Events;

/**
 * A workspace's country changed in Settings → Localisation (#296), published after the catalog commit. Billing writes
 * whether it moved the billing currency to the workspace's audit log (#147: the country decides the billing currency
 * until the workspace pays; after that only Trik HQ changes it).
 */
final readonly class WorkspaceCountryChanged
{
    public function __construct(
        public string $workspaceId,
        public string $from,
        public string $to,
        public ?string $actorId,
    ) {}
}
