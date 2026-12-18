<?php

declare(strict_types=1);

namespace Modules\Payments\Infrastructure;

use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Finds a payment gateway account's workspace from its webhook URL, before any workspace is active: payments_account_route() on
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
        $row = $this->router->first("payments.account:{$accountId}", fn (Connection $db): mixed => $db->selectOne(
            'select workspace_id from payments_account_route(?::uuid)', [$accountId],
        ));

        return is_object($row) && is_scalar($row->workspace_id ?? null) ? (string) $row->workspace_id : null;
    }

    /** The workspace of a link from its fake page token's hash (payments_link_route(), ids only). */
    public function workspaceOfToken(string $tokenHash): ?string
    {
        $row = $this->router->first("payments.link:{$tokenHash}", fn (Connection $db): mixed => $db->selectOne(
            'select workspace_id from payments_link_route(?)', [$tokenHash],
        ));

        return is_object($row) && is_scalar($row->workspace_id ?? null) ? (string) $row->workspace_id : null;
    }
}
