<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;

/**
 * A pre-filled checkout link to the connected store (#214): the customer pays and the order comes back through the
 * store's webhooks like any other store order.
 *
 *  - Shopify: a cart permalink, `https://<shop>/cart/<variant id>:<quantity>,…` (any number of lines);
 *  - WooCommerce: `https://<site>/?add-to-cart=<product id>&quantity=<n>` (one line: WooCommerce's link takes one product).
 *
 * Built from the platforms' public link formats; untested against a live store. Every line must come from the same active
 * store; anything else is null with the reason.
 *
 * @phpstan-import-type Row from ProductCatalog
 */
final class CheckoutLinks
{
    /**
     * @param  list<array{product: Row, variant_id: string|null, quantity: int}>  $lines
     * @return array{url: string|null, reason: string|null}
     */
    public function forLines(array $lines): array
    {
        if ($lines === []) {
            return ['url' => null, 'reason' => 'cart-empty'];
        }
        $storeIds = array_values(array_unique(array_map(fn (array $l): ?string => $l['product']['store_id'], $lines)));
        if (count($storeIds) !== 1 || $storeIds[0] === null) {
            return ['url' => null, 'reason' => 'checkout-link-unsupported'];
        }
        /** @var Store|null $store */
        $store = Store::query()->whereKey($storeIds[0])->where('status', StoreStatus::Active)->first();
        if ($store === null) {
            return ['url' => null, 'reason' => 'store-not-connected'];
        }

        if ($store->platform === Platform::Shopify) {
            $parts = [];
            foreach ($lines as $l) {
                $variant = $l['variant_id'] ?? (count($l['product']['variants']) === 1 ? $l['product']['variants'][0]['id'] : null);
                if ($variant === null || preg_match('/^\d{1,20}$/', $variant) !== 1) {
                    return ['url' => null, 'reason' => 'variant-required'];
                }
                $parts[] = $variant.':'.max(1, $l['quantity']);
            }
            if (preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $store->shop_domain) !== 1) {
                return ['url' => null, 'reason' => 'checkout-link-unsupported'];
            }

            return ['url' => 'https://'.$store->shop_domain.'/cart/'.implode(',', $parts), 'reason' => null];
        }

        if ($store->platform === Platform::WooCommerce) {
            $site = is_string($store->config['url'] ?? null) ? rtrim((string) $store->config['url'], '/') : null;
            if (count($lines) !== 1 || $site === null || ! str_starts_with($site, 'https://')) {
                return ['url' => null, 'reason' => 'checkout-link-unsupported'];
            }
            $id = $lines[0]['variant_id'] ?? $lines[0]['product']['external_id'];
            if (preg_match('/^\d{1,20}$/', $id) !== 1) {
                return ['url' => null, 'reason' => 'checkout-link-unsupported'];
            }

            return ['url' => $site.'/?'.http_build_query(['add-to-cart' => $id, 'quantity' => max(1, $lines[0]['quantity'])]), 'reason' => null];
        }

        return ['url' => null, 'reason' => 'checkout-link-unsupported'];
    }
}
