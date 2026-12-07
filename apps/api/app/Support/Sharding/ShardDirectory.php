<?php

declare(strict_types=1);

namespace App\Support\Sharding;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * Where each workspace lives (ADR 0015): `workspaces.shard` in the catalog. Remembered per process: a workspace
 * moves only through a planned move, which calls forget().
 *
 * One database (every shard is the catalog's): no lookup at all.
 */
final class ShardDirectory
{
    /** @var array<string, int> */
    private array $known = [];

    public function __construct(private readonly Shards $shards, private readonly DatabaseManager $db) {}

    /** The workspace's shard. An unknown workspace is on the first shard (its queries find nothing there either). */
    public function of(string $workspaceId): int
    {
        if ($this->shards->isSingle()) {
            return $this->shards->ids()[0];
        }

        if (isset($this->known[$workspaceId])) {
            return $this->known[$workspaceId];
        }

        $shard = $this->catalog()->table('workspaces')->where('id', $workspaceId)->value('shard');
        if ($shard === null) {
            return $this->shards->ids()[0]; // not remembered: it may be created a moment later
        }
        if (! $this->shards->exists((int) $shard)) {
            throw new RuntimeException("Workspace {$workspaceId} is on shard {$shard}, which this server has no connection for.");
        }

        return $this->known[$workspaceId] = (int) $shard;
    }

    /**
     * The shard for a new workspace: its organization's (an organization's views read its workspaces together), or
     * for a new organization the configured shard, or the one with the fewest workspaces.
     */
    public function place(?string $organizationId): int
    {
        if ($this->shards->isSingle()) {
            return $this->shards->ids()[0];
        }

        if ($organizationId !== null) {
            $shard = $this->catalog()->table('workspaces')->where('organization_id', $organizationId)->orderBy('created_at')->value('shard');
            if ($shard !== null) {
                return (int) $shard;
            }
        }

        $configured = config('shards.placement');
        if (is_int($configured) && $this->shards->exists($configured)) {
            return $configured;
        }

        $counts = $this->catalog()->table('workspaces')->selectRaw('shard, count(*) as n')->groupBy('shard')->pluck('n', 'shard');
        $ids = $this->shards->ids();
        usort($ids, fn (int $a, int $b): int => [(int) ($counts[$a] ?? 0), $a] <=> [(int) ($counts[$b] ?? 0), $b]);

        return $ids[0];
    }

    /** The workspace's database: its shard's app connection (the catalog's, with one database). */
    public function connection(string $workspaceId): Connection
    {
        return $this->db->connection($this->shards->app($this->of($workspaceId)));
    }

    /**
     * Workspaces grouped by their shard's app connection, in one catalog query (HQ pages of many workspaces).
     *
     * @param  list<string>  $workspaceIds
     * @return array<string, list<string>> app connection => its workspaces
     */
    public function group(array $workspaceIds): array
    {
        if ($this->shards->isSingle()) {
            return $workspaceIds === [] ? [] : [$this->shards->app($this->shards->ids()[0]) => $workspaceIds];
        }

        $shards = $this->catalog()->table('workspaces')->whereIn('id', $workspaceIds)->pluck('shard', 'id');
        $groups = [];
        foreach ($workspaceIds as $id) {
            $shard = (int) ($shards[$id] ?? $this->shards->ids()[0]);
            if ($this->shards->exists($shard)) {
                $groups[$this->shards->app($shard)][] = $id;
            }
        }

        return $groups;
    }

    /** After a workspace has moved (or in tests). */
    public function forget(?string $workspaceId = null): void
    {
        if ($workspaceId === null) {
            $this->known = [];
        } else {
            unset($this->known[$workspaceId]);
        }
    }

    /** The catalog's app connection: `workspaces` has no row-level security, and this sees the caller's transaction. */
    private function catalog(): Connection
    {
        return $this->db->connection($this->shards->catalog());
    }
}
