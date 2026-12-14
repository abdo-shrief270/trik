<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Authorization\MemberAccess;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/** Every member of the active workspace with what they may do (Team's agent list and assignment, #86, #58). */
final class WorkspaceMembers
{
    /** @return array<string, MemberAccess> user id => access, in joining order; two queries whatever the size */
    public function all(string $workspaceId): array
    {
        $members = WorkspaceMember::query()->where('workspace_id', $workspaceId)->orderBy('created_at')->orderBy('id')->get();
        $customIds = $members->pluck('custom_role_id')->filter()->unique()->values()->all();
        // custom roles are tenant data (row-level security): read inside the workspace, like the permission gate
        $custom = $customIds === [] ? collect() : CustomRole::query()->whereIn('id', $customIds)->get()->keyBy('id');

        $out = [];
        foreach ($members as $m) {
            $out[$m->user_id] = $m->role === WorkspaceRole::Custom
                ? new MemberAccess(WorkspaceRole::Custom->value, array_values($custom->get((string) $m->custom_role_id)->permissions ?? []), $m->custom_role_id)
                : new MemberAccess($m->role->value, $m->role->grants());
        }

        return $out;
    }
}
