<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\Jobs\BackfillShopifyOrders;
use Modules\Commerce\Application\Jobs\SyncShopifyProducts;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\Shopify\ShopifyApp;
use Modules\Commerce\Domain\Shopify\TokenGrant;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\StoreRouter;

/**
 * The last step of every way to connect a Shopify store (OAuth from Trik, a claimed install, a link made inside Shopify):
 * the member may still connect stores in that workspace, the shop is in no other one, then the token is stored encrypted
 * and the import is queued.
 */
final class ShopifyConnect
{
    public const PERMISSION = 'commerce.stores.manage';

    public function __construct(
        private readonly StoreRouter $router,
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
    ) {}

    /**
     * @param  list<string>  $also  other permissions the member needs for this way to connect
     *
     * @throws InstallFailed forbidden, store-connected-elsewhere
     */
    public function assertCanConnect(string $workspaceId, string $userId, ShopDomain $shop, array $also = []): void
    {
        // the member may have lost the permission (or left) since they clicked "Connect"
        $access = $this->permissions->access($workspaceId, $userId);
        foreach ([self::PERMISSION, ...$also] as $permission) {
            if ($access === null || ! $this->registry->allows($access->grants, $permission)) {
                throw new InstallFailed('forbidden');
            }
        }

        $route = $this->router->byShop(Platform::Shopify, $shop->value);
        if ($route !== null && $route['workspace_id'] !== $workspaceId) {
            throw new InstallFailed('store-connected-elsewhere');
        }
    }

    /** @throws InstallFailed store-connected-elsewhere */
    public function connect(string $workspaceId, string $userId, ShopDomain $shop, TokenGrant $grant, ShopifyApp $app): Store
    {
        return $this->tenant->run($workspaceId, function () use ($shop, $grant, $app, $userId): Store {
            try {
                return DB::transaction(function () use ($shop, $grant, $app, $userId): Store {
                    /** @var Store $store */
                    $store = Store::query()->firstOrNew(['platform' => Platform::Shopify, 'shop_domain' => $shop->value]);
                    if (isset($store->config['button_url'])) { // a new installation has no metafield yet (PublishShopifyButton)
                        $store->config = array_diff_key($store->config, ['button_url' => true]);
                    }
                    $store->fill([
                        ...ShopifyTokens::columns($grant, $app),
                        'status' => StoreStatus::Active,
                        'installed_by' => $userId,
                        'installed_at' => now(),
                        'uninstalled_at' => null,
                        'last_error' => null, 'last_error_detail' => null, 'last_error_at' => null,
                    ])->save();

                    BackfillShopifyOrders::dispatch($store->workspace_id, $store->id)->afterCommit();
                    if (in_array('read_products', array_map('trim', explode(',', $grant->scope)), true)) {
                        SyncShopifyProducts::dispatch($store->workspace_id, $store->id)->afterCommit(); // #116
                    }

                    return $store;
                });
            } catch (UniqueConstraintViolationException) {
                // another workspace connected the same shop a moment ago
                throw new InstallFailed('store-connected-elsewhere');
            }
        });
    }
}
