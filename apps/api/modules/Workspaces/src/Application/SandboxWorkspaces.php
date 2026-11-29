<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Features\Features;
use Illuminate\Support\Facades\DB;
use Modules\Workspaces\Domain\OrganizationRole;
use Modules\Workspaces\Infrastructure\Models\Organization;
use Modules\Workspaces\Infrastructure\Models\OrganizationMember;
use Modules\Workspaces\Infrastructure\Models\Workspace;

/**
 * Lab (sandbox) workspaces, ADR 0014. Other modules ask is() before talking to the outside world: a sandbox
 * workspace's numbers and stores never call a provider. The answer never changes for a workspace, so it's cached.
 */
final class SandboxWorkspaces
{
    public const string ORGANIZATION = 'Trik Lab';

    /** @var array<string, bool> */
    private array $known = [];

    public function __construct(
        private readonly CreateWorkspace $create,
        private readonly CreateOrganization $organizations,
    ) {}

    public function is(string $workspaceId): bool
    {
        // workspaces is a registry table (no RLS): readable from any context
        return $this->known[$workspaceId] ??= (bool) Workspace::query()->whereKey($workspaceId)->value('sandbox');
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_values(Workspace::query()->where('sandbox', true)->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * Deletes a sandbox workspace and, by foreign-key cascade, everything in it (cascades bypass row-level security).
     * Refuses any other workspace.
     */
    public function delete(string $workspaceId): void
    {
        $deleted = DB::table('workspaces')->where('id', $workspaceId)->where('sandbox', true)->delete();
        if ($deleted !== 1) {
            throw new \InvalidArgumentException('Not a sandbox workspace.');
        }
        unset($this->known[$workspaceId]);
        Features::forget($workspaceId);
    }

    /** A new lab workspace for a staff member, in their own "Trik Lab" organization (created on first use). */
    public function create(string $name, string $ownerId): WorkspaceData
    {
        return DB::transaction(function () use ($name, $ownerId): WorkspaceData {
            $orgId = Organization::query()
                ->where('name', self::ORGANIZATION)
                ->whereIn('id', OrganizationMember::query()->where('user_id', $ownerId)->where('role', OrganizationRole::Owner)->select('organization_id'))
                ->value('id') ?? $this->organizations->handle(self::ORGANIZATION, $ownerId)->id;

            $workspace = $this->create->handle($name, $ownerId, (string) $orgId);
            Workspace::query()->whereKey($workspace->id)->update(['sandbox' => true]);
            $this->known[$workspace->id] = true;
            Features::forget($workspace->id); // a sandbox workspace has every feature: drop any cached "not sandbox"

            return $workspace;
        });
    }
}
