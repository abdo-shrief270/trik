<?php

declare(strict_types=1);

namespace App\Support\Sharding;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * The databases (ADR 0015): the catalog, and the shards that hold the workspaces' data. Connection names only; which
 * shard a workspace lives on is the ShardDirectory's job.
 */
final class Shards
{
    public function __construct(private readonly DatabaseManager $db) {}

    /** The catalog's app connection (row-level security applies). */
    public function catalog(): string
    {
        return (string) config('shards.catalog', 'pgsql');
    }

    /** The catalog's owner connection: migrations and system work, ids only. */
    public function catalogOwner(): string
    {
        return (string) config('shards.catalog_owner', 'owner');
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_keys($this->map());
    }

    public function exists(int $id): bool
    {
        return isset($this->map()[$id]);
    }

    /** A shard's app connection (row-level security applies). */
    public function app(int $id): string
    {
        return $this->map()[$id]['app'] ?? throw new InvalidArgumentException("Unknown shard {$id}.");
    }

    /** A shard's owner connection: system work across its workspaces, ids only. */
    public function owner(int $id): string
    {
        return $this->map()[$id]['owner'] ?? throw new InvalidArgumentException("Unknown shard {$id}.");
    }

    /**
     * A transaction on the catalog, whatever workspace (shard) is active: `DB::transaction()` would open it on the
     * default connection, which is the active workspace's shard.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function catalogTransaction(callable $callback): mixed
    {
        return $this->db->connection($this->catalog())->transaction(fn () => $callback());
    }

    /** True when every shard is the catalog's database (one database: nothing to route or copy). */
    public function isSingle(): bool
    {
        foreach ($this->map() as $connections) {
            if ($connections['app'] !== $this->catalog()) {
                return false;
            }
        }

        return true;
    }

    /** True when the shard's tables live in the catalog's database (its rows need no copy). */
    public function isCatalog(int $id): bool
    {
        return $this->app($id) === $this->catalog();
    }

    /** @return list<string> the app connections of the catalog and every shard, each database once */
    public function appConnections(): array
    {
        return array_values(array_unique([$this->catalog(), ...array_column($this->map(), 'app')]));
    }

    /** @return list<string> the owner connections of the catalog and every shard, each database once (migrations) */
    public function ownerConnections(): array
    {
        return array_values(array_unique([$this->catalogOwner(), ...array_column($this->map(), 'owner')]));
    }

    /**
     * The shards' owner connections, each database once: where system work across workspaces runs (sweeps, ticks,
     * partitions). One database: ['owner'].
     *
     * @return list<string>
     */
    public function shardOwners(): array
    {
        return array_values(array_unique(array_map($this->owner(...), $this->ids())));
    }

    /**
     * Runs the callback on each shard's owner connection: system work across workspaces (ids only). Once per
     * database: shards that share one (a misconfiguration, or shard 1 and the catalog) are visited once.
     *
     * @template T
     *
     * @param  callable(Connection, int): T  $callback
     * @return array<int, T> shard id => result
     */
    public function eachOwner(callable $callback): array
    {
        $results = [];
        $seen = [];
        foreach ($this->ids() as $id) {
            $owner = $this->owner($id);
            if (isset($seen[$owner])) {
                continue;
            }
            $seen[$owner] = true;
            $results[$id] = $callback($this->db->connection($owner), $id);
        }

        return $results;
    }

    /** @return array<int, array{app: string, owner: string}> */
    private function map(): array
    {
        /** @var array<int, array{app: string, owner: string}> $map */
        $map = (array) config('shards.shards', [1 => ['app' => 'pgsql', 'owner' => 'owner']]);

        return $map;
    }
}
