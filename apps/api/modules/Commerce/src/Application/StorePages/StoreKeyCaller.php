<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\StorePages;

use App\Support\Commerce\StoreCaller;
use App\Support\Commerce\StoreCallerResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\StoreApi\StoreApiKeys;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreApiKey;
use Modules\Commerce\Infrastructure\StoreRouter;

/**
 * The store pages API with a store API key (the WooCommerce plugin): `Authorization: Bearer trk_live_…` with the scopes
 * `pages:read` / `pages:write`. The key's SHA-256 finds the store (live keys of active stores only), so revoking the key or
 * disconnecting the store ends it at once. A key with `pages:read` may also ask for a shopper's confirm link: the store's own
 * server does, after it checked the order itself.
 */
final class StoreKeyCaller implements StoreCallerResolver
{
    public function __construct(private readonly StoreRouter $router, private readonly TenantContext $tenant) {}

    public function recognises(Request $request): bool
    {
        return str_starts_with((string) $request->bearerToken(), 'trk_');
    }

    public function resolve(Request $request): ?StoreCaller
    {
        $key = (string) $request->bearerToken();
        $route = StoreApiKeys::wellFormed($key) ? $this->router->byApiKey(StoreApiKeys::hash($key)) : null;
        if ($route === null) {
            return null;
        }

        return $this->tenant->run($route['workspace_id'], function () use ($route): ?StoreCaller {
            $row = StoreApiKey::query()->find($route['key_id']);
            $platform = Store::query()->whereKey($route['store_id'])->first(['id', 'platform'])?->platform;
            if ($row === null || ! $row->live() || $platform === null) {
                return null;
            }
            // "last used", at most one write a minute per key
            DB::table('commerce_api_keys')->where('id', $row->id)
                ->where(fn ($q) => $q->whereNull('last_used_at')->orWhere('last_used_at', '<', now()->subMinute()))
                ->update(['last_used_at' => now()]);
            $scopes = array_values(array_intersect([StoreCaller::READ, StoreCaller::WRITE], $row->scopes));
            if (in_array(StoreCaller::READ, $scopes, true)) {
                $scopes[] = StoreCaller::SHOPPER;
            }

            return new StoreCaller($route['workspace_id'], $route['store_id'], $platform === Platform::WooCommerce ? 'woocommerce' : 'store_api',
                ['type' => 'store_key', 'id' => $row->id, 'label' => $row->prefix], $scopes);
        });
    }
}
