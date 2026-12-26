<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WriteBack;

use Modules\Addresses\Domain\Currency;
use Modules\Commerce\Application\Catalog\Fields as F;
use Modules\Commerce\Application\WooCommerce\WooCommerceMapper;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\WooCommerce\WooCommerceClient;
use Modules\Orders\Application\ItemsEdit;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Domain\OrderLines;

/**
 * Puts the items agreed in Trik on the WooCommerce order (#111, #118) with one update: WooCommerce moves the stock of the
 * lines that change by itself, and every line gets its share of the agreed total. The same rules as ShopifyItems: the order
 * must still be the one the change was agreed on, a new item must be exactly one product or variation (by its SKU), and
 * orders with fees or taxes Trik doesn't know are left to a person.
 */
final class WooItems
{
    public function __construct(private readonly WooCommerceClient $client, private readonly WooCommerceMapper $mapper) {}

    /** @return array{changed: bool, updated_at: string|null} */
    public function write(Store $store, int $id, ItemsEdit $edit): array
    {
        $order = F::arr($this->client->get($store, "orders/{$id}")['body']);
        $now = array_map(fn (OrderItemInput $i): array => ['id' => (string) $i->externalId, 'title' => $i->title, 'variant' => $i->variant, 'sku' => $i->sku, 'quantity' => $i->quantity], array_values($this->mapper->order($order, $store)->input->items));
        $total = F::money($order['total'] ?? null, $edit->currency);
        if (OrderLines::same($edit->lines, $now) && $total === $edit->storeTotal) {
            return ['changed' => false, 'updated_at' => self::modified($order)];
        }
        if (! in_array($order['status'] ?? null, ['pending', 'on-hold', 'processing'], true)) {
            throw new WriteRefused(WriteRefused::NOT_EDITABLE, 'The order is '.F::str($order['status'] ?? null, 30).' in WooCommerce.');
        }
        if ($edit->baseLines === null || ! OrderLines::same($edit->baseLines, $now)) {
            throw new WriteRefused(WriteRefused::CHANGED, 'The items were changed in WooCommerce too.');
        }
        $shipping = F::money($order['shipping_total'] ?? null, $edit->currency) ?? 0;
        $lines = array_sum(array_map(fn (array $l): int => F::money($l['total'] ?? null, $edit->currency) ?? 0, F::list($order['line_items'] ?? null)));
        if ($total !== $lines + $shipping) {
            throw new WriteRefused(WriteRefused::TOTAL, 'The order has fees or taxes: change the items in WooCommerce.');
        }

        $moved = $edit->baseShipping !== null && $edit->baseShipping !== $edit->shipping;
        $body = ['line_items' => $this->lines($store, $edit, LinePlan::of($now, $edit->lines), $edit->storeTotal - ($moved ? $edit->shipping : $shipping))];
        if ($moved) {
            $body['shipping_lines'] = self::shipping(F::list($order['shipping_lines'] ?? null), $edit);
        }
        $after = $this->client->put($store, "orders/{$id}", $body);
        if (F::money($after['total'] ?? null, $edit->currency) !== $edit->storeTotal) {
            throw new WriteRefused(WriteRefused::TOTAL, 'WooCommerce came to '.F::str($after['total'] ?? null, 30).', the customer agreed to '.Currency::plain($edit->storeTotal, $edit->currency).'.');
        }

        return ['changed' => true, 'updated_at' => self::modified($after)];
    }

    /**
     * Each line with its share of `$worth`, to the last piastre.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(Store $store, ItemsEdit $edit, LinePlan $plan, int $worth): array
    {
        $out = [];
        $full = [];
        foreach ($plan->quantities as $id => $quantity) {
            $out[] = ['id' => (int) $id, 'quantity' => $quantity];
            $full[] = $quantity * ($plan->agreed[$id]['unit_price'] ?? 0);
        }
        foreach ($plan->add as $line) {
            $out[] = [...$this->product($store, $line), 'quantity' => $line['quantity']];
            $full[] = $line['quantity'] * $line['unit_price'];
        }
        $left = array_sum($full);
        if ($worth < 0 || $worth > $left) {
            throw new WriteRefused(WriteRefused::TOTAL, 'The agreed total is more than the items and the delivery.');
        }
        foreach ($full as $i => $price) {
            if ($out[$i]['quantity'] === 0) {
                continue; // removed
            }
            $share = $left === 0 ? 0 : intdiv($worth * $price, $left);
            $worth -= $share;
            $left -= $price;
            $out[$i] += ['subtotal' => Currency::plain($price, $edit->currency), 'total' => Currency::plain($share, $edit->currency)];
        }

        return $out;
    }

    /**
     * @param  array{title: string, variant: string|null, sku: string|null, quantity: int, unit_price: int, external_id: string|null}  $line
     * @return array{product_id: int, variation_id?: int}
     */
    private function product(Store $store, array $line): array
    {
        $sku = F::str($line['sku'], 100);
        $found = $sku === null ? [] : array_values(array_filter(F::list($this->client->get($store, 'products', ['sku' => $sku])['body']),
            fn (array $p): bool => mb_strtolower((string) F::str($p['sku'] ?? null)) === mb_strtolower($sku)));
        $p = count($found) === 1 ? $found[0] : [];
        $id = (int) F::int($p['id'] ?? null);
        $type = $p['type'] ?? 'simple';
        // a size the SKU isn't, or a product whose size isn't known, would be the wrong goods: never guessed
        $sized = $type === 'variation'
            ? array_filter(F::list($p['attributes'] ?? null), fn (array $a): bool => $line['variant'] !== null && ! str_contains(self::norm($line['variant']), self::norm((string) F::str($a['option'] ?? null)))) === []
            : $type === 'simple' && $line['variant'] === null;
        if ($id === 0 || ! $sized) {
            throw new WriteRefused(WriteRefused::PRODUCT, 'No single product in WooCommerce is certainly "'.$line['title'].($line['variant'] === null ? '' : ' / '.$line['variant']).'".');
        }

        return $type === 'variation' ? ['product_id' => (int) F::int($p['parent_id'] ?? null), 'variation_id' => $id] : ['product_id' => $id];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private static function shipping(array $lines, ItemsEdit $edit): array
    {
        $price = Currency::plain($edit->shipping, $edit->currency);
        if ($lines === []) {
            return [['method_id' => 'flat_rate', 'method_title' => 'Shipping', 'total' => $price]];
        }

        return array_map(fn (int $i): array => ['id' => (int) F::int($lines[$i]['id'] ?? null), 'total' => $i === 0 ? $price : Currency::plain(0, $edit->currency)], array_keys($lines));
    }

    /** @param array<string, mixed> $order */
    private static function modified(array $order): ?string
    {
        $at = F::str($order['date_modified_gmt'] ?? null, 40);

        return $at === null ? null : $at.'Z';
    }

    private static function norm(string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
    }
}
