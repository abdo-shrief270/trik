<?php

declare(strict_types=1);

namespace Modules\Developer\Infrastructure;

use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;

/**
 * The workspace of a live developer key, from its SHA-256, before any workspace is active (#286): the narrow
 * SECURITY DEFINER developer_key_route() on each shard (ids only, live keys only).
 */
final class KeyRouter
{
    public function __construct(private readonly ShardRouter $router) {}

    /** @return array{workspace_id: string, key_id: string}|null */
    public function byHash(string $hash): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            return null;
        }
        $row = $this->router->first("developer.key:{$hash}", fn (Connection $db): mixed => $db->selectOne('select workspace_id, key_id from developer_key_route(?)', [$hash]));
        if ($row === null) {
            return null;
        }
        $r = get_object_vars($row);

        return ['workspace_id' => (string) $r['workspace_id'], 'key_id' => (string) $r['key_id']];
    }
}
