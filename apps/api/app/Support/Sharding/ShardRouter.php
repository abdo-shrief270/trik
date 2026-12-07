<?php

declare(strict_types=1);

namespace App\Support\Sharding;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Finds things before any workspace is active (ADR 0015): a webhook's number or store, a privacy request's shop. Each
 * shard answers for its own rows through the same narrow SECURITY DEFINER functions; the router asks them in turn and
 * remembers which shard answered for a key (a number or store never changes shard), so a known key costs one query.
 * An unknown key costs one indexed lookup per shard: fine for a handful of shards. With many, put a routing index in
 * the catalog instead (the ADR's later step).
 *
 * One database: one query on it, as before.
 */
final class ShardRouter
{
    private const int REMEMBERED = 50_000;

    /** @var array<string, int> key => shard id */
    private array $known = [];

    public function __construct(private readonly DatabaseManager $db, private readonly Shards $shards) {}

    /**
     * The first shard's answer for $key, or null when no shard has one.
     *
     * @template T
     *
     * @param  callable(Connection): (T|null)  $lookup
     * @return T|null
     */
    public function first(string $key, callable $lookup): mixed
    {
        $remembered = $this->known[$key] ?? null;
        if ($remembered !== null) {
            $found = $lookup($this->connection($remembered));
            if ($found !== null) {
                return $found;
            }
            unset($this->known[$key]);
        }

        foreach ($this->databases() as $id) {
            if ($id === $remembered) {
                continue;
            }
            $found = $lookup($this->connection($id));
            if ($found !== null) {
                if (count($this->known) >= self::REMEMBERED) {
                    $this->known = [];
                }
                $this->known[$key] = $id;

                return $found;
            }
        }

        return null;
    }

    /**
     * Every shard's answers, together (privacy requests: a shop's stores in any workspace).
     *
     * @template T
     *
     * @param  callable(Connection): iterable<T>  $lookup
     * @return list<T>
     */
    public function all(callable $lookup): array
    {
        $all = [];
        foreach ($this->databases() as $id) {
            foreach ($lookup($this->connection($id)) as $item) {
                $all[] = $item;
            }
        }

        return $all;
    }

    /** @return list<int> one shard id per database */
    private function databases(): array
    {
        $seen = [];
        foreach ($this->shards->ids() as $id) {
            $seen[$this->shards->app($id)] ??= $id;
        }

        return array_values($seen);
    }

    private function connection(int $shard): Connection
    {
        return $this->db->connection($this->shards->app($shard));
    }
}
