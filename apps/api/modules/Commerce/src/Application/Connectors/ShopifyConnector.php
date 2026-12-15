<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Connectors;

use Modules\Commerce\Application\Jobs\BackfillShopifyOrders;
use Modules\Commerce\Application\Jobs\SyncShopifyProducts;
use Modules\Commerce\Application\Jobs\WriteBackShopifyOrder;
use Modules\Commerce\Application\Shopify\ShopifyWebhookHandler;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreWebhookEvent;

/** Shopify (#332, #116): OAuth app, signed webhooks, GraphQL bulk backfill, tags / cancel / address / fulfilment back. */
final class ShopifyConnector implements StoreConnector
{
    public function __construct(private readonly ShopifyWebhookHandler $handler) {}

    public function platform(): Platform
    {
        return Platform::Shopify;
    }

    public function capabilities(): array
    {
        return ['orders_in', 'status_out', 'backfill', 'products', 'customers', 'carts', 'fulfillment_out', 'api_keys', 'webhooks_out'];
    }

    public function handle(StoreWebhookEvent $event, Store $store): string
    {
        return $this->handler->handle($event, $store);
    }

    public function writeBack(string $workspaceId, string $orderId, string $what): void
    {
        WriteBackShopifyOrder::dispatch($workspaceId, $orderId, $what);
    }

    public function backfill(Store $store): void
    {
        $store->update(['backfill' => ['status' => 'queued']]);
        BackfillShopifyOrders::dispatch($store->workspace_id, $store->id);
        if (in_array('read_products', $store->grantedScopes(), true)) {
            SyncShopifyProducts::dispatch($store->workspace_id, $store->id);
        }
    }
}
