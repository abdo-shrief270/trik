<?php

declare(strict_types=1);

namespace App\Support\Sharding;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The catalog's database (ADR 0015), for query-builder code on catalog tables (config/shards.php): users, workspaces,
 * membership, roles, HQ, support. `DB::table()` follows the active workspace to its shard; this never does. Catalog
 * models need none of this (`OnCatalog`). An architecture test (ShardHomesTest) rejects `DB::table('<catalog table>')`.
 *
 * Resolves the connection on every call (Octane: no state kept between requests).
 */
final class Catalog
{
    public static function connection(): Connection
    {
        return DB::connection(app(Shards::class)->catalog());
    }

    public static function table(string $table, ?string $as = null): Builder
    {
        return self::connection()->table($table, $as);
    }

    /**
     * @template T
     *
     * @param  Closure(Connection): T  $callback
     * @param  int<1, max>  $attempts
     * @return T
     */
    public static function transaction(Closure $callback, int $attempts = 1): mixed
    {
        return self::connection()->transaction($callback, $attempts);
    }

    /** Runs $callback once the catalog's current transaction commits (at once when there is none). */
    public static function afterCommit(callable $callback): void
    {
        self::connection()->afterCommit($callback);
    }

    /**
     * @param  array<int|string, mixed>  $bindings
     * @return array<int, object>
     */
    public static function select(string $query, array $bindings = []): array
    {
        return self::connection()->select($query, $bindings);
    }

    /** @param array<int|string, mixed> $bindings */
    public static function selectOne(string $query, array $bindings = []): mixed
    {
        return self::connection()->selectOne($query, $bindings);
    }
}
