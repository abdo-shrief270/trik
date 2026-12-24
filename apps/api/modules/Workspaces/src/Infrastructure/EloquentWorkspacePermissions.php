<?php

declare(strict_types=1);

namespace Modules\Workspaces\Infrastructure;

use App\Support\Authorization\MemberAccess;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Tenancy\TenantContext;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

final class EloquentWorkspacePermissions implements WorkspacePermissions
{
    public function access(string $workspaceId, string $userId): ?MemberAccess
    {
        $member = WorkspaceMember::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->first();

        if ($member === null) {
            return null;
        }

        if ($member->role !== WorkspaceRole::Custom) {
            return new MemberAccess($member->role->value, $member->role->grants());
        }

        // Custom roles are tenant data (row-level security): read them inside the workspace, which a store's callback (Shopify,
        // WooCommerce, EasyOrders, Google) is not in yet when it checks the member again.
        $tenant = app(TenantContext::class);
        $find = fn (): ?CustomRole => $member->custom_role_id === null ? null : CustomRole::query()->where('workspace_id', $workspaceId)->find($member->custom_role_id); // several may be readable
        $role = in_array($workspaceId, $tenant->readable(), true) ? $find() : $tenant->run($workspaceId, $find);

        return new MemberAccess(WorkspaceRole::Custom->value, array_values($role->permissions ?? []), $member->custom_role_id);
    }
}
