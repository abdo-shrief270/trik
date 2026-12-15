<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure;

use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Modules\Commerce\Domain\Platform;

/**
 * Finds the workspace a shop is connected to before any workspace is active (webhooks, installs),
 * through the narrow SECURITY DEFINER commerce_store_route(): ids only, active connections only.
 */
final class StoreRouter
{
    public function __construct(private readonly ShardRouter $router) {}

    /** @return array{workspace_id: string, store_id: string}|null */
    public function byShop(Platform $platform, string $shopDomain): ?array
    {
        $row = $this->router->first("commerce.shop:{$platform->value}:{$shopDomain}", fn (Connection $db): mixed => $db->selectOne('select workspace_id, store_id from commerce_store_route(?, ?)', [$platform->value, $shopDomain]));

        return $row === null ? null : ['workspace_id' => (string) $row->workspace_id, 'store_id' => (string) $row->store_id];
    }

    /**
     * The active store whose webhook URL carries this token (EasyOrders). Only the token's SHA-256 is stored.
     *
     * @return array{workspace_id: string, store_id: string}|null
     */
    public function byWebhookToken(string $token): ?array
    {
        if (strlen($token) < 32 || strlen($token) > 128) {
            return null;
        }

        $hash = hash('sha256', $token);
        $row = $this->router->first("commerce.hook:{$hash}", fn (Connection $db): mixed => $db->selectOne('select workspace_id, store_id from commerce_store_by_hook(?)', [$hash]));
        if ($row === null) {
            return null;
        }
        $r = get_object_vars($row);

        return ['workspace_id' => (string) $r['workspace_id'], 'store_id' => (string) $r['store_id']];
    }

    /**
     * Every store record of a shop, any status and workspace (privacy requests).
     *
     * @return list<array{workspace_id: string, store_id: string, status: string}>
     */
    public function history(Platform $platform, string $shopDomain): array
    {
        $stores = [];
        foreach ($this->router->all(fn (Connection $db): array => $db->select('select workspace_id, store_id, status from commerce_store_history(?, ?)', [$platform->value, $shopDomain])) as $row) {
            $r = get_object_vars($row);
            $stores[] = ['workspace_id' => (string) $r['workspace_id'], 'store_id' => (string) $r['store_id'], 'status' => (string) $r['status']];
        }

        return $stores;
    }

    /**
     * The live key with this SHA-256, and its store (active stores only), before any workspace is active (#121).
     *
     * @return array{workspace_id: string, store_id: string, key_id: string}|null
     */
    public function byApiKey(string $hash): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            return null;
        }
        $row = $this->router->first("commerce.key:{$hash}", fn (Connection $db): mixed => $db->selectOne('select workspace_id, store_id, key_id from commerce_store_by_api_key(?)', [$hash]));
        if ($row === null) {
            return null;
        }
        $r = get_object_vars($row);

        return ['workspace_id' => (string) $r['workspace_id'], 'store_id' => (string) $r['store_id'], 'key_id' => (string) $r['key_id']];
    }
}
