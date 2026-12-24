<?php

declare(strict_types=1);

namespace Modules\Commerce\Application;

use Modules\Commerce\Application\Shopify\ShopifyTokens;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;

/**
 * Disconnects a store: drops its token and stops routing its webhooks here (the app stays in the store until the seller
 * removes it there). The seller's own "Disconnect" and Trik staff's force-disconnect (#424) both use this.
 * Call inside the store's workspace.
 */
final class DisconnectStore
{
    /** @return bool false when it was already not active */
    public function handle(string $storeId): bool
    {
        $store = Store::query()->find($storeId) ?? throw new \InvalidArgumentException('No such store.');
        if ($store->status !== StoreStatus::Active) {
            return false;
        }
        $store->update(['status' => StoreStatus::Disconnected, ...ShopifyTokens::NONE, 'uninstalled_at' => now()]);

        return true;
    }
}
