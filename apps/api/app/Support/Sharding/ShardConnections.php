<?php

declare(strict_types=1);

namespace App\Support\Sharding;

/**
 * Builds the shards' database connections from the environment (ADR 0015). Used by config/database.php and
 * config/shards.php only, which pass `env` in as $env (it works while the configuration is built, not once cached).
 *
 *   TRIK_SHARDS=1,2                    the shard ids (default: 1)
 *   DB_SHARD_2_HOST, _PORT, _DATABASE  where shard 2 lives; _READ_HOST, _READ_PORT for its synchronous replicas;
 *   DB_SHARD_2_USERNAME, _PASSWORD     credentials (default: the catalog's), and _OWNER_USERNAME, _OWNER_PASSWORD
 *
 * A shard with neither a host nor a database of its own **is** the catalog's database: its connections are the
 * catalog's (`pgsql`, `owner`). Shard 1 is that by default, which is today's single-database setup.
 */
final class ShardConnections
{
    /**
     * @param  callable(string): mixed  $env
     * @return list<int>
     */
    public static function ids(callable $env): array
    {
        $raw = $env('TRIK_SHARDS');
        $ids = array_values(array_unique(array_map('intval', array_filter(explode(',', is_scalar($raw) && (string) $raw !== '' ? (string) $raw : '1'), 'is_numeric'))));
        sort($ids);

        return $ids !== [] && min($ids) >= 1 ? $ids : [1];
    }

    /**
     * @param  callable(string): mixed  $env
     * @return array<int, array{app: string, owner: string}> shard id => its connection names
     */
    public static function map(callable $env): array
    {
        $map = [];
        foreach (self::ids($env) as $id) {
            $map[$id] = self::ownDatabase($env, $id) ? ['app' => "shard_{$id}", 'owner' => "shard_{$id}_owner"] : ['app' => 'pgsql', 'owner' => 'owner'];
        }

        return $map;
    }

    /**
     * The shards' connections, copied from the catalog's and pointed at each shard's database.
     *
     * @param  array<string, mixed>  $app  the catalog's app connection (`pgsql`)
     * @param  array<string, mixed>  $owner  the catalog's owner connection (`owner`)
     * @param  callable(string): mixed  $env
     * @return array<string, array<string, mixed>>
     */
    public static function make(array $app, array $owner, callable $env): array
    {
        $get = fn (int $id, string $key): ?string => self::read($env, $id, $key);
        $connections = [];
        foreach (self::ids($env) as $id) {
            if (! self::ownDatabase($env, $id)) {
                continue;
            }
            $where = [
                'url' => null,
                'host' => $get($id, 'HOST') ?? $app['host'],
                'port' => $get($id, 'PORT') ?? $app['port'],
                'database' => $get($id, 'DATABASE') ?? $app['database'],
            ];
            $shard = [...array_diff_key($app, array_flip(['read', 'write', 'sticky'])), ...$where,
                'username' => $get($id, 'USERNAME') ?? $app['username'],
                'password' => $get($id, 'PASSWORD') ?? $app['password'],
            ];
            if (($read = $get($id, 'READ_HOST')) !== null) {
                $shard = [...$shard,
                    'read' => ['host' => explode(',', $read), 'port' => $get($id, 'READ_PORT') ?? $where['port']],
                    'write' => ['host' => [$where['host']]],
                    'sticky' => false,
                ];
            }
            $connections["shard_{$id}"] = $shard;
            $connections["shard_{$id}_owner"] = [...$owner, ...$where,
                'username' => $get($id, 'OWNER_USERNAME') ?? $get($id, 'USERNAME') ?? $owner['username'],
                'password' => $get($id, 'OWNER_PASSWORD') ?? $get($id, 'PASSWORD') ?? $owner['password'],
            ];
        }

        return $connections;
    }

    /** @param callable(string): mixed $env */
    private static function ownDatabase(callable $env, int $id): bool
    {
        return self::read($env, $id, 'HOST') !== null || self::read($env, $id, 'DATABASE') !== null;
    }

    /** @param callable(string): mixed $env */
    private static function read(callable $env, int $id, string $key): ?string
    {
        $value = $env("DB_SHARD_{$id}_{$key}");

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
