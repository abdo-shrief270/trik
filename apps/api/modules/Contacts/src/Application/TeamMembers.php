<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;

/** Who may own a deal or a task: a member of the active workspace who can see customers. */
final class TeamMembers
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
    ) {}

    /** 422 on `$field` unless the person is a member who can see customers. */
    public function assertOwner(string $userId, string $field = 'owner_id'): void
    {
        if (! $this->mayOwn($userId)) {
            throw Problem::invalid([$field => ['That person is not on this workspace\'s team or cannot see customers.']]);
        }
    }

    /** Is the person (still) a member who can see customers? A task's reminder goes only to such an owner. */
    public function mayOwn(string $userId): bool
    {
        $access = Str::isUuid($userId) ? $this->permissions->access($this->tenant->require(), $userId) : null;

        return $access !== null && $this->registry->allows($access->grants, 'contacts.contacts.view');
    }
}
