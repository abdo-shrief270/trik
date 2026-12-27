<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Authorization\MemberAccess;
use App\Support\Authorization\PermissionRegistry;
use App\Support\Http\Problem;
use App\Support\Realtime\Live;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/**
 * Custom roles: a name and a list of grants from the permission catalogue.
 *  - Owner-level powers (`*`, deleting the workspace, managing billing, the data export) are never available to custom roles.
 *  - Nobody can grant more than they hold themselves (no escalation through a role), and
 *    nobody can edit or delete the custom role they are assigned.
 */
final class ManageRoles
{
    // billing: choosing, paying and cancelling the plan and exporting everything stay with owners (#151, #153)
    private const FORBIDDEN_GRANTS = ['*', 'workspace.*', 'workspace.workspace.delete', 'billing.*', 'billing.subscription.*', 'billing.subscription.manage', 'billing.exports.*', 'billing.exports.create'];

    public function __construct(
        private readonly PermissionRegistry $registry,
        private readonly AuditLog $audit,
        private readonly TenantContext $context,
    ) {}

    /** @param list<string> $permissions */
    public function create(MemberAccess $actor, string $name, ?string $description, array $permissions): CustomRole
    {
        $this->assertName($name);
        $clean = $this->clean($permissions);
        $this->assertWithinCeiling($actor, $clean);

        $role = CustomRole::query()->create(['name' => $name, 'description' => $description, 'permissions' => $clean]);
        $this->log('role.created', ['role_id' => $role->id, 'name' => $name, 'permissions' => $clean]);

        return $role;
    }

    /**
     * @param  string|false|null  $description  false leaves it as it is, null clears it
     * @param  list<string>|null  $permissions
     */
    public function update(MemberAccess $actor, CustomRole $role, ?string $name, string|false|null $description, ?array $permissions): CustomRole
    {
        $this->assertNotOwnRole($actor, $role);

        if ($name !== null && $name !== $role->name) {
            $this->assertName($name);
            $role->name = $name;
        }

        if ($description !== false) {
            $role->description = $description;
        }

        if ($permissions !== null) {
            $clean = $this->clean($permissions);
            $this->assertWithinCeiling($actor, $clean);
            $role->permissions = $clean;
        }

        $changed = $role->isDirty('permissions');
        $role->save();
        if ($changed) {
            foreach (WorkspaceMember::query()->where('workspace_id', $role->workspace_id)->where('custom_role_id', $role->id)->pluck('user_id') as $userId) {
                Live::accessChanged((string) $userId, $role->workspace_id);
            }
        }
        $this->log('role.updated', ['role_id' => $role->id, 'name' => $role->name, 'permissions' => $role->permissions]);

        return $role;
    }

    public function delete(MemberAccess $actor, CustomRole $role): void
    {
        $this->assertNotOwnRole($actor, $role);

        if (WorkspaceMember::query()->where('custom_role_id', $role->id)->exists()) {
            throw Problem::conflict('role-in-use', 'Move the members who have this role to another role first.');
        }

        $role->delete();
        $this->log('role.deleted', ['role_id' => $role->id, 'name' => $role->name]);
    }

    /** @param array<string, mixed> $data */
    private function log(string $action, array $data): void
    {
        $id = Auth::id();
        $this->audit->workspace($this->context->require(), $action, is_string($id) ? $id : null, data: $data);
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    private function clean(array $permissions): array
    {
        $clean = array_values(array_unique(array_map('trim', $permissions)));
        $errors = [];

        foreach ($clean as $i => $grant) {
            if (in_array(ltrim($grant, '!'), self::FORBIDDEN_GRANTS, true)) {
                $errors["permissions.{$i}"] = ["{$grant} is reserved for owners."];
            } elseif (! $this->registry->isValidGrant($grant)) {
                $errors["permissions.{$i}"] = ["{$grant} is not a known permission."];
            }
        }

        if ($errors !== []) {
            throw Problem::invalid($errors);
        }

        sort($clean);

        return $clean;
    }

    /** @param list<string> $grants */
    private function assertWithinCeiling(MemberAccess $actor, array $grants): void
    {
        $mine = $this->registry->expand($actor->grants);
        $beyond = array_values(array_diff($this->registry->expand($grants), $mine));

        if ($beyond !== []) {
            throw Problem::forbidden('beyond-own-permissions', 'You can only grant permissions you have yourself. Not yours: '.implode(', ', $beyond).'.');
        }
    }

    private function assertNotOwnRole(MemberAccess $actor, CustomRole $role): void
    {
        if ($actor->customRoleId === $role->id) {
            throw Problem::forbidden('cannot-edit-own-role', 'Ask an owner or admin to change the role you have.');
        }
    }

    private function assertName(string $name): void
    {
        if (CustomRole::query()->where('name', $name)->exists()) {
            throw Problem::invalid(['name' => ['A role with this name already exists.']]);
        }
    }
}
