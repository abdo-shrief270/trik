<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

use DateTimeImmutable;
use Modules\Commerce\Application\Catalog\CartInput;
use Modules\Commerce\Application\Catalog\CustomerInput;
use Modules\Commerce\Application\Catalog\Fields as F;
use Modules\Commerce\Application\Catalog\ProductInput;

/** Shopify products, customers and checkouts (webhook REST JSON, or a GraphQL product node) into catalog rows (#116). */
final class ShopifyCatalogMapper
{
    /**
     * @param  array<string, mixed>  $p  products/create|update; null when it has no id
     * @param  string  $currency  the workspace's: Shopify's product carries a price without its currency
     * @param  array<string, array{stock: int|null, tracked: bool|null}>  $known  what the last delivery said, by variant id: a webhook
     *                                                                            doesn't say whether Shopify counts the stock
     */
    public function product(array $p, string $currency, bool $deleted = false, array $known = []): ?ProductInput
    {
        $id = F::str($p['id'] ?? null, 64);
        if ($id === null) {
            return null;
        }
        $variants = [];
        $stock = null;
        $unlimited = false;
        foreach (F::list($p['variants'] ?? null) as $v) {
            $variantId = (string) F::str($v['id'] ?? '', 64);
            $qty = F::int($v['inventory_quantity'] ?? null);
            // a number that moves is counted; only the full sync (GraphQL) says that one isn't
            $moved = $qty !== null && (($known[$variantId]['stock'] ?? $qty) !== $qty || (F::int($v['old_inventory_quantity'] ?? null) ?? $qty) !== $qty);
            $tracked = is_bool($v['tracked'] ?? null) ? $v['tracked'] : ($moved ? true : ($known[$variantId]['tracked'] ?? null));
            if ($tracked === false || (($v['inventory_policy'] ?? null) === 'continue' && $qty !== null && $qty <= 0)) {
                $qty = null; // no number to go by, or sold without stock on purpose: never out of stock
                $unlimited = true;
            }
            $stock = $qty === null ? $stock : (int) $stock + max(0, $qty);
            $variants[] = ['external_id' => $variantId, 'title' => F::str($v['title'] ?? null) ?? '', 'sku' => F::str($v['sku'] ?? null, 100), 'price' => F::money($v['price'] ?? null, $currency), 'stock' => $qty, 'tracked' => $tracked];
        }
        $image = F::arr($p['image'] ?? null)['src'] ?? (F::list($p['images'] ?? null)[0]['src'] ?? null);

        return new ProductInput(
            externalId: $id,
            title: F::str($p['title'] ?? null, 500) ?? 'Product '.$id,
            updatedAt: F::date($p['updated_at'] ?? null) ?? new DateTimeImmutable,
            status: $deleted ? 'deleted' : (in_array($p['status'] ?? null, ['active', 'draft', 'archived'], true) ? (string) $p['status'] : 'active'),
            sku: $variants[0]['sku'] ?? null,
            price: $variants[0]['price'] ?? null,
            currency: $currency,
            stock: $unlimited ? null : $stock,
            imageUrl: F::url($image),
            variants: $variants,
        );
    }

    /** @param array<string, mixed> $node a GraphQL product (ShopifyQueries::PRODUCTS) */
    public function productNode(array $node, string $currency): ?ProductInput
    {
        $rest = [
            'id' => $node['legacyResourceId'] ?? null, 'title' => $node['title'] ?? null, 'updated_at' => $node['updatedAt'] ?? null,
            'status' => is_string($node['status'] ?? null) ? strtolower($node['status']) : null,
            'image' => ['src' => data_get($node, 'featuredMedia.preview.image.url')],
            'variants' => array_map(fn (array $v): array => ['id' => $v['legacyResourceId'] ?? null, 'title' => $v['title'] ?? null, 'sku' => $v['sku'] ?? null, 'price' => $v['price'] ?? null, 'inventory_quantity' => $v['inventoryQuantity'] ?? null,
                'inventory_policy' => is_string($v['inventoryPolicy'] ?? null) ? strtolower($v['inventoryPolicy']) : null, 'tracked' => data_get($v, 'inventoryItem.tracked')], F::list(data_get($node, 'variants.nodes'))),
        ];
        $product = $this->product($rest, $currency);
        if ($product === null) {
            return null;
        }

        return new ProductInput($product->externalId, $product->title, $product->updatedAt, $product->status, $product->sku, $product->price, $currency, $product->stock, $product->imageUrl, F::url($node['onlineStoreUrl'] ?? null), $product->variants);
    }

    /** @param array<string, mixed> $c customers/create|update */
    public function customer(array $c): ?CustomerInput
    {
        $id = F::str($c['id'] ?? null, 64);
        if ($id === null) {
            return null;
        }
        $consent = F::arr($c['email_marketing_consent'] ?? null)['state'] ?? null;
        $name = trim(((string) F::str($c['first_name'] ?? null)).' '.((string) F::str($c['last_name'] ?? null)));

        return new CustomerInput(
            externalId: $id,
            updatedAt: F::date($c['updated_at'] ?? null) ?? new DateTimeImmutable,
            phone: F::phone([$c['phone'] ?? null, F::arr($c['default_address'] ?? null)['phone'] ?? null]),
            name: $name === '' ? null : $name,
            email: F::str($c['email'] ?? null),
            ordersCount: F::int($c['orders_count'] ?? null),
            totalSpent: F::money($c['total_spent'] ?? null, F::str($c['currency'] ?? null, 3) ?? 'EGP'),
            acceptsMarketing: is_string($consent) ? $consent === 'subscribed' : null,
        );
    }

    /** @param array<string, mixed> $c checkouts/create|update (keyed by its token, which orders carry as checkout_token) */
    public function checkout(array $c): ?CartInput
    {
        $token = F::str($c['token'] ?? null, 128);
        if ($token === null) {
            return null;
        }
        $shipping = F::arr($c['shipping_address'] ?? null);
        $customer = F::arr($c['customer'] ?? null);
        $name = F::str($shipping['name'] ?? null) ?? (trim(((string) F::str($customer['first_name'] ?? null)).' '.((string) F::str($customer['last_name'] ?? null))) ?: null);

        $currency = F::str($c['currency'] ?? $c['presentment_currency'] ?? null, 3);

        return new CartInput(
            externalId: $token,
            updatedAt: F::date($c['updated_at'] ?? null) ?? new DateTimeImmutable,
            phone: F::phone([$shipping['phone'] ?? null, F::arr($c['billing_address'] ?? null)['phone'] ?? null, $c['phone'] ?? null, $customer['phone'] ?? null]),
            name: $name,
            email: F::str($c['email'] ?? null),
            currency: $currency,
            total: F::money($c['total_price'] ?? null, $currency ?? 'EGP'),
            items: array_map(fn (array $l): array => ['title' => F::str($l['title'] ?? null) ?? 'Item', 'quantity' => max(1, (int) ($l['quantity'] ?? 1)), 'unit_price' => F::money($l['price'] ?? null, $currency ?? 'EGP'), 'sku' => F::str($l['sku'] ?? null, 100), 'product_id' => F::str($l['product_id'] ?? null, 64)], F::list($c['line_items'] ?? null)),
            recoveryUrl: F::url($c['abandoned_checkout_url'] ?? null),
            completed: ($c['completed_at'] ?? null) !== null,
        );
    }
}
