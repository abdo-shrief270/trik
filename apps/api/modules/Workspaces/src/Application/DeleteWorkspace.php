<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Features\Features;
use App\Support\Sharding\ShardMirror;
use App\Support\Sharding\Shards;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a workspace and everything in it (#427). Only `platform:run-deletions` calls this, after two staff and 24
 * hours. Every tenant table references `workspaces` with `on delete cascade`
 * (WorkspaceDeletionTest checks that no new one forgets it), so one delete on the owner connection removes the lot:
 * conversations, messages, orders, contacts, stores, numbers, members, roles, invitations, the workspace audit log.
 * Users stay (they may belong to other workspaces); the platform audit log stays (it has no foreign key).
 */
final class DeleteWorkspace
{
    public function __construct(private readonly Shards $shards, private readonly ShardMirror $mirror) {}

    /** @return bool false when it was already gone */
    public function handle(string $workspaceId): bool
    {
        $deleted = DB::connection($this->shards->catalogOwner())->table('workspaces')->where('id', $workspaceId)->delete() === 1;
        $this->mirror->remove($workspaceId); // and its shard's copy, which cascades to its data there (ADR 0015)
        WorkspaceStatus::invalidate($workspaceId);
        Features::invalidate($workspaceId);

        return $deleted;
    }
}
