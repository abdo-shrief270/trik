<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use Modules\Workspaces\Infrastructure\Models\Invitation;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/** The active workspace's team for the setup checklist: how many people, and the invitations nobody answered yet. Counts only. */
final class TeamStanding
{
    /** @return array{members: int, invitations: int, invited_at: string|null} */
    public function of(string $workspaceId): array
    {
        $open = Invitation::query()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->orderByDesc('created_at')->limit(100)->get(['id', 'created_at']);

        return [
            'members' => WorkspaceMember::query()->where('workspace_id', $workspaceId)->count(),
            'invitations' => $open->count(),
            'invited_at' => $open->first()?->created_at?->toIso8601String(),
        ];
    }
}
