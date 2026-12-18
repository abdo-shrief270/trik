<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;

/**
 * An account's workspace before any workspace is active (webhooks, the website chat): channels_account_route(), a
 * narrow definer function returning ids only, asked on each shard. Only active accounts answer.
 */
final class MetaRouting
{
    public function __construct(private readonly ShardRouter $router) {}

    /** @return array{workspace_id: string, account_id: string}|null */
    public function route(string $kind, string $externalId): ?array
    {
        if ($externalId === '' || strlen($externalId) > 64) {
            return null;
        }
        $row = $this->router->first("channels.account:{$kind}:{$externalId}", fn (Connection $db): mixed => $db->selectOne('select workspace_id, account_id from channels_account_route(?, ?)', [$kind, $externalId]));

        return $row === null ? null : ['workspace_id' => (string) $row->workspace_id, 'account_id' => (string) $row->account_id];
    }
}
