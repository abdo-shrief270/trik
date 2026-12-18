<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;

/** The people supervision is about: members of this workspace who answer customers (`inbox.conversations.reply`). */
final class TeamPeople
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
    ) {}

    public function isAgent(string $userId): bool
    {
        if (! Str::isUuid($userId)) {
            return false;
        }
        $access = $this->permissions->access($this->tenant->require(), $userId);

        return $access !== null && $this->registry->allows($access->grants, 'inbox.conversations.reply');
    }

    public function assertAgent(string $userId, string $field): void
    {
        if (! $this->isAgent($userId)) {
            throw Problem::invalid([$field => ['Not a member of this workspace who answers customers.']]);
        }
    }
}
