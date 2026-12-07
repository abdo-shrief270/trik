<?php

declare(strict_types=1);

namespace App\Support\Sharding;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Keeps each shard's copies of its workspaces' rows, and of their organizations' (ADR 0015): shard tables reference
 * `workspaces` (and it references `workspaces_organizations`), so the rows must exist there too. The catalog's row is
 * the truth; a copy is the whole row, so joins on a shard see what the catalog has.
 *
 * Called by every write to those tables (create, rename, suspend, sandbox, delete). Inside the catalog's transaction,
 * after its write: if copying fails, the catalog's write rolls back too; if the catalog rolls back later, an
 * unreachable copy is left on the shard, which nothing reads. Deleting a workspace's copy deletes its data on the
 * shard (foreign keys cascade).
 *
 * Writes through the shard's app connection: neither table has row-level security, and cascades run as the tables'
 * owner. So in tests the copies are part of the test's transaction on that shard, and roll back with it.
 *
 * One database (every shard is the catalog's): nothing to copy.
 */
final class ShardMirror
{
    public function __construct(private readonly Shards $shards, private readonly DatabaseManager $db) {}

    /** Copies the workspace's row (and its organization's) to its shard, or removes the copy if it was deleted. */
    public function workspace(string $workspaceId): void
    {
        if ($this->shards->isSingle()) {
            return;
        }

        $row = $this->catalog()->table('workspaces')->where('id', $workspaceId)->first();
        if ($row === null) {
            $this->onShards(fn (Connection $shard) => $shard->table('workspaces')->where('id', $workspaceId)->delete());

            return;
        }

        $shard = (int) $row->shard;
        if ($this->shards->isCatalog($shard)) {
            return;
        }

        $shardDb = $this->db->connection($this->shards->app($shard));
        $this->copyOrganization((string) $row->organization_id, $shardDb);
        // Slugs are unique in the catalog, so another copy holding this slug is stale: left by a catalog transaction
        // that rolled back after copying. Rename it rather than delete it (deleting would cascade to any data on it).
        $shardDb->table('workspaces')->where('slug', $row->slug)->where('id', '!=', $row->id)
            ->update(['slug' => $shardDb->raw("left(slug, 60) || '~stale~' || id")]);
        $this->upsert($shardDb, 'workspaces', (array) $row);
    }

    /**
     * After a workspace is deleted from the catalog: removes its copies, and so (foreign keys cascade) its data on its
     * shard. By id, without reading the catalog again; safe to repeat.
     */
    public function remove(string $workspaceId): void
    {
        if (! $this->shards->isSingle()) {
            $this->onShards(fn (Connection $shard) => $shard->table('workspaces')->where('id', $workspaceId)->delete());
        }
    }

    /** Copies the organization's row to every shard holding one of its workspaces, or removes it if deleted. */
    public function organization(string $organizationId): void
    {
        if ($this->shards->isSingle()) {
            return;
        }

        $shards = $this->catalog()->table('workspaces')->where('organization_id', $organizationId)->distinct()->pluck('shard');
        foreach ($shards as $shard) {
            if (! $this->shards->isCatalog((int) $shard)) {
                $this->copyOrganization($organizationId, $this->db->connection($this->shards->app((int) $shard)));
            }
        }
    }

    private function copyOrganization(string $organizationId, Connection $shardDb): void
    {
        $row = $this->catalog()->table('workspaces_organizations')->where('id', $organizationId)->first();
        if ($row !== null) {
            $this->upsert($shardDb, 'workspaces_organizations', (array) $row);
        }
    }

    /** @param array<string, mixed> $row */
    private function upsert(Connection $shardDb, string $table, array $row): void
    {
        $shardDb->table($table)->upsert([$row], ['id'], array_values(array_diff(array_keys($row), ['id'])));
    }

    /** @param callable(Connection): mixed $callback */
    private function onShards(callable $callback): void
    {
        foreach ($this->shards->ids() as $id) {
            if (! $this->shards->isCatalog($id)) {
                $callback($this->db->connection($this->shards->app($id)));
            }
        }
    }

    /** The catalog's app connection: it sees the caller's (uncommitted) catalog write. */
    private function catalog(): Connection
    {
        return $this->db->connection($this->shards->catalog());
    }
}
