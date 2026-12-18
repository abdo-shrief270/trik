<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure;

use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Finds a courier account's workspace from its webhook URL, before any workspace is active: couriers_account_route() on
 * each shard (ids only, active accounts only), remembered per account by the ShardRouter.
 */
final class AccountRouter
{
    public function __construct(private readonly ShardRouter $router) {}

    public function workspaceOf(string $accountId): ?string
    {
        if (! Str::isUuid($accountId)) {
            return null;
        }
        $row = $this->router->first("couriers.account:{$accountId}", fn (Connection $db): mixed => $db->selectOne(
            'select workspace_id from couriers_account_route(?::uuid)', [$accountId],
        ));

        return is_object($row) && is_scalar($row->workspace_id ?? null) ? (string) $row->workspace_id : null;
    }
}
