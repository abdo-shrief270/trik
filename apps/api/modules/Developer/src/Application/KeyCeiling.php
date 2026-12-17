<?php

declare(strict_types=1);

namespace Modules\Developer\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use Modules\Developer\Domain\Scope;

/**
 * The grant ceiling over a key's life (#286): a key never does more than the member who made it (or last rotated or
 * re-scoped it) can do now. Demoted, the key's scopes shrink to what the member still holds; gone from the workspace,
 * the key is suspended (null). Read per request, like a member's own grants (one indexed read, no cache to go stale).
 * Call inside the workspace.
 */
final class KeyCeiling
{
    public function __construct(private readonly WorkspacePermissions $permissions, private readonly PermissionRegistry $registry) {}

    /**
     * @param  list<string>  $scopes  the key's stored scopes
     * @return list<string>|null the scopes it may use now; null when its maker has left the workspace
     */
    public function scopes(string $workspaceId, ?string $madeBy, array $scopes): ?array
    {
        if ($madeBy === null) {
            return Scope::normalise($scopes);
        }
        $access = $this->permissions->access($workspaceId, $madeBy);
        if ($access === null) {
            return null;
        }

        return Scope::within($scopes, fn (string $permission): bool => $this->registry->allows($access->grants, $permission));
    }

    /** May this member see customers' phones and emails (a webhook made in the app reveals them only then)? */
    public function revealsPersonalData(string $workspaceId, ?string $memberId): bool
    {
        $access = $memberId === null ? null : $this->permissions->access($workspaceId, $memberId);

        return $access !== null && $this->registry->allows($access->grants, 'contacts.pii.view');
    }
}
