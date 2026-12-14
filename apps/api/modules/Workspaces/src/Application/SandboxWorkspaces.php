<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Features\Features;
use App\Support\Sharding\ShardMirror;
use App\Support\Sharding\Shards;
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
        private readonly Shards $shards,
        private readonly ShardMirror $mirror,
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
        $deleted = DB::connection($this->shards->catalog())->table('workspaces')->where('id', $workspaceId)->where('sandbox', true)->delete();
        if ($deleted !== 1) {
            throw new \InvalidArgumentException('Not a sandbox workspace.');
        }
        $this->mirror->remove($workspaceId); // its shard's copy goes too, and its data with it
        unset($this->known[$workspaceId]);
        Features::invalidate($workspaceId);
    }

    /** A new lab workspace for a staff member, in their own "Trik Lab" organization (created on first use). */
    public function create(string $name, string $ownerId): WorkspaceData
    {
        return $this->shards->catalogTransaction(function () use ($name, $ownerId): WorkspaceData {
            $orgId = Organization::query()
                ->where('name', self::ORGANIZATION)
                ->whereIn('id', OrganizationMember::query()->where('user_id', $ownerId)->where('role', OrganizationRole::Owner)->select('organization_id'))
                ->value('id') ?? $this->organizations->handle(self::ORGANIZATION, $ownerId)->id;

            return $this->createIn($name, $ownerId, (string) $orgId);
        });
    }

    /**
     * A new lab workspace in an existing organization (the demo dataset's, `trik:demo`): placed on its organization's
     * shard like any workspace, then flagged as a sandbox, so it only ever talks to the Lab's fake provider and store.
     */
    public function createIn(string $name, string $ownerId, string $organizationId): WorkspaceData
    {
        return $this->shards->catalogTransaction(function () use ($name, $ownerId, $organizationId): WorkspaceData {
            $workspace = $this->create->handle($name, $ownerId, $organizationId);
            Workspace::query()->whereKey($workspace->id)->update(['sandbox' => true]);
            $this->mirror->workspace($workspace->id);
            $this->known[$workspace->id] = true;
            Features::invalidate($workspace->id); // a sandbox workspace has every feature: drop any cached "not sandbox"

            return $workspace;
        });
    }
}
