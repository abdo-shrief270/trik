<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Features\Features;
use App\Support\Sharding\ShardMirror;
use App\Support\Sharding\Shards;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
        // Its numbers stop receiving first, in a statement of its own: the delete below locks the workspace's row for as
        // long as the cascade takes, and a delivery for it would wait there, and with it the batch of other workspaces'
        // messages it is stored with (ADR 0017).
        foreach ($this->shards->shardOwners() as $shard) {
            DB::connection($shard)->table('whatsapp_numbers')->where('workspace_id', $workspaceId)->where('status', 'active')->update(['status' => 'disconnected', 'updated_at' => now()]);
        }
        $row = DB::connection($this->shards->catalogOwner())->table('workspaces')->where('id', $workspaceId)->first(['organization_id', 'name']);
        $deleted = DB::connection($this->shards->catalogOwner())->table('workspaces')->where('id', $workspaceId)->delete() === 1;
        if ($deleted && $row !== null) {
            // the organization's log keeps the record (#373); the row's workspace link goes null with the workspace
            DB::connection($this->shards->catalogOwner())->table('workspaces_organization_audit_events')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => (string) $row->organization_id, 'actor_id' => null,
                'action' => 'workspace.deleted', 'subject_workspace_id' => null,
                'data' => json_encode(['workspace_id' => $workspaceId, 'name' => $row->name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        }
        $this->mirror->remove($workspaceId); // and its shard's copy, which cascades to its data there (ADR 0015)
        WorkspaceStatus::invalidate($workspaceId);
        Features::invalidate($workspaceId);

        return $deleted;
    }
}
