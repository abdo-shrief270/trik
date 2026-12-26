<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

use Modules\Commerce\Application\Catalog\StoreCatalog;
use Modules\Commerce\Application\ImportStoreOrder;
use Modules\Commerce\Application\Jobs\RefreshShopifyOrder;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreWebhookEvent;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * What a Shopify delivery does, by topic. Returns the outcome kept on the delivery:
 *  - orders/create|updated|cancelled  the order is recorded, or "stale" (a newer version was applied),
 *                                     or "skipped:<reason>" (no phone, no items);
 *  - fulfillments/create|update       the order is re-read through GraphQL (the payload is a fulfillment,
 *                                     not the order), queued as its own job;
 *  - products/*, customers/*           kept in the store's catalog (#116, StoreCatalog), versioned by updated_at;
 *  - checkouts/create|update          kept as carts (abandoned until completed; an order's checkout_token completes it);
 *  - app/uninstalled                  the store is marked uninstalled and its token dropped.
 */
final class ShopifyWebhookHandler
{
    public const ORDER_TOPICS = ['orders/create', 'orders/updated', 'orders/cancelled'];

    public const FULFILLMENT_TOPICS = ['fulfillments/create', 'fulfillments/update'];

    public const CATALOG_TOPICS = ['products/create', 'products/update', 'products/delete', 'customers/create', 'customers/update', 'checkouts/create', 'checkouts/update'];

    public const TOPICS = [...self::ORDER_TOPICS, ...self::FULFILLMENT_TOPICS, ...self::CATALOG_TOPICS, 'app/uninstalled'];

    public function __construct(
        private readonly ShopifyOrderMapper $mapper,
        private readonly ImportStoreOrder $import,
        private readonly ShopifyCatalogMapper $catalogMapper,
        private readonly StoreCatalog $catalog,
        private readonly WorkspaceLocale $locale,
    ) {}

    public function handle(StoreWebhookEvent $event, Store $store): string
    {
        if ($event->topic === 'app/uninstalled') {
            if ($store->status === StoreStatus::Active) {
                $store->update(['status' => StoreStatus::Uninstalled, ...ShopifyTokens::NONE, 'uninstalled_at' => now()]);
            }

            return 'uninstalled';
        }

        if ($store->status !== StoreStatus::Active) {
            return 'ignored:store-inactive'; // a late delivery after a disconnect
        }

        if (in_array($event->topic, self::CATALOG_TOPICS, true)) {
            return $this->catalog($event, $store);
        }

        if (in_array($event->topic, self::ORDER_TOPICS, true)) {
            $checkout = $event->payload['checkout_token'] ?? null;
            if (is_string($checkout) && $checkout !== '') {
                $this->catalog->completeCarts($store, mb_substr($checkout, 0, 128));
            }
            try {
                return $this->import->handle($store->id, $this->mapper->fromWebhook($event->payload));
            } catch (UnmappableOrder $e) {
                return 'skipped:'.$e->reason;
            }
        }

        if (in_array($event->topic, self::FULFILLMENT_TOPICS, true)) {
            $orderId = $event->payload['order_id'] ?? null;
            if (! is_int($orderId) && ! (is_string($orderId) && ctype_digit($orderId))) {
                return 'skipped:no-order';
            }
            RefreshShopifyOrder::dispatch($store->workspace_id, $store->id, (string) $orderId)->afterCommit();

            return 'refresh-queued';
        }

        return 'ignored:topic';
    }

    private function catalog(StoreWebhookEvent $event, Store $store): string
    {
        $p = $event->payload;
        [$kind, $result] = match (true) {
            str_starts_with($event->topic, 'products/') => ['product', ($in = $this->catalogMapper->product($p, $this->locale->get($store->workspace_id)['currency'], $event->topic === 'products/delete', $this->catalog->variantStock($store, (string) (is_scalar($p['id'] ?? null) ? $p['id'] : '')))) === null ? null : $this->catalog->products($store, [$in])],
            str_starts_with($event->topic, 'customers/') => ['customer', ($in = $this->catalogMapper->customer($p)) === null ? null : $this->catalog->customers($store, [$in])],
            default => ['cart', ($in = $this->catalogMapper->checkout($p)) === null ? null : $this->catalog->carts($store, [$in])],
        };

        return $result === null ? "skipped:no-{$kind}" : ($result['applied'] > 0 ? "{$kind}:saved" : 'stale');
    }
}
