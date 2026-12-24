<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Connectors;

use Modules\Commerce\Application\Catalog\StoreCatalog;
use Modules\Commerce\Application\ImportStoreOrder;
use Modules\Commerce\Application\Jobs\BackfillWooCommerce;
use Modules\Commerce\Application\Jobs\WriteBackWooCommerceOrder;
use Modules\Commerce\Application\Shopify\UnmappableOrder;
use Modules\Commerce\Application\WooCommerce\WooCommerceMapper;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreWebhookEvent;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * WooCommerce (#118): REST API keys (or WooCommerce's approval page), HMAC-signed webhooks for orders, customers and
 * products, a 90-day import, status and notes back. Abandoned carts: WooCommerce has no API for them; the plugin in
 * integrations/woocommerce sends them through the store API (carts:write).
 */
final class WooCommerceConnector implements StoreConnector
{
    public function __construct(
        private readonly WooCommerceMapper $mapper,
        private readonly ImportStoreOrder $import,
        private readonly StoreCatalog $catalog,
        private readonly WorkspaceLocale $locale,
    ) {}

    public function platform(): Platform
    {
        return Platform::WooCommerce;
    }

    public function capabilities(): array
    {
        return ['orders_in', 'status_out', 'backfill', 'products', 'customers', 'carts', 'api_keys', 'webhooks_out'];
    }

    public function handle(StoreWebhookEvent $event, Store $store): string
    {
        if ($store->status !== StoreStatus::Active) {
            return 'ignored:store-inactive';
        }
        $topic = substr($event->topic, strlen('woocommerce/'));
        $p = $event->payload;

        if ($topic === 'order.created' || $topic === 'order.updated') {
            try {
                return $this->import->handle($store->id, $this->mapper->order($p, $store));
            } catch (UnmappableOrder $e) {
                return 'skipped:'.$e->reason;
            }
        }
        if (str_starts_with($topic, 'product.')) {
            $product = $this->mapper->product($p, $this->locale->get($store->workspace_id)['currency'], $topic === 'product.deleted');

            return $product === null ? 'skipped:no-product' : ($this->catalog->products($store, [$product])['applied'] > 0 ? 'product:saved' : 'stale');
        }
        if (str_starts_with($topic, 'customer.')) {
            $customer = $this->mapper->customer($p);

            return $customer === null ? 'skipped:no-customer' : ($this->catalog->customers($store, [$customer])['applied'] > 0 ? 'customer:saved' : 'stale');
        }

        return 'ignored:topic';
    }

    public function writeBack(string $workspaceId, string $orderId, string $what): void
    {
        if ($what !== 'fulfillment') {
            WriteBackWooCommerceOrder::dispatch($workspaceId, $orderId, $what);
        }
    }

    public function backfill(Store $store): void
    {
        $store->update(['backfill' => ['status' => 'queued']]);
        BackfillWooCommerce::dispatch($store->workspace_id, $store->id, 'orders', 1);
    }
}
