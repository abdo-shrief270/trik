<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Commerce\OrderStock;
use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Orders\Application\OrderReader;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\Selling\Infrastructure\Models\SellingSettings;

/**
 * One-tap re-order (#218): the customer's last order (or one they name) mapped back to today's catalogue (by the chat
 * checkout's reference, else by SKU), put in the conversation's cart at today's prices, and offered to the customer
 * with one "Confirm order" button. Lines that can't be sold any more are left out and listed.
 */
final class Reorder
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly ProductCatalog $catalog,
        private readonly Carts $carts,
        private readonly CartMessages $messages,
        private readonly OrderStock $stock,
    ) {}

    /**
     * @return array{order_id: string, number: string, placed_at: string, lines: list<array{title: string, variant: string|null, quantity: int, then_unit_price: int, product_id: string|null, variant_id: string|null, unit_price: int|null, in_stock: bool, available: bool, stock: int|null}>}
     */
    public function preview(string $conversationId, ?string $orderId): array
    {
        $contactId = $this->carts->contactOf($conversationId);
        $orderId ??= $this->orders->recentIdsForContact($contactId, 1)[0] ?? throw Problem::notFound('no-previous-order', 'This customer has no order to repeat.');
        $r = $this->orders->receipt($orderId);
        if ($r === null || $r['contact_id'] !== $contactId) {
            throw Problem::notFound('no-previous-order', 'This customer has no such order.');
        }
        $lines = $this->lines($r['items']);

        return ['order_id' => $r['id'], 'number' => $r['number'], 'placed_at' => $r['placed_at'], 'lines' => $lines];
    }

    /**
     * Fills the conversation's cart with the order's lines that can be sold (409 `cart-not-empty` unless `$replace`) and,
     * when `$send`, offers it to the customer with "Confirm order".
     *
     * @return array{summary: array<string, mixed>, skipped: list<array<string, mixed>>, message_ids: list<string>}
     */
    public function start(string $conversationId, ?string $orderId, bool $replace, bool $send, ?string $actorId): array
    {
        $preview = $this->preview($conversationId, $orderId);
        $sellable = array_values(array_filter($preview['lines'], fn (array $l): bool => $l['available'] && $l['in_stock']));
        $skipped = array_values(array_filter($preview['lines'], fn (array $l): bool => ! ($l['available'] && $l['in_stock'])));
        if ($sellable === []) {
            throw Problem::make(409, 'nothing-to-reorder', 'None of the products of this order can be sold now.', ['skipped' => $skipped]);
        }

        $cart = $this->carts->openOrCreate($conversationId, 'reorder', $actorId);
        $cart = DB::transaction(function () use ($cart, $sellable, $replace, $preview): Cart {
            /** @var Cart $cart */
            $cart = Cart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
            if ($cart->items !== [] && ! $replace) {
                throw Problem::conflict('cart-not-empty', 'The cart already has products: send replace=true to start it again from the order.');
            }
            $items = [];
            foreach (array_slice($sellable, 0, Cart::MAX_LINES) as $l) {
                $items[] = ['id' => (string) Str::uuid7(), 'product_id' => (string) $l['product_id'], 'variant_id' => $l['variant_id'], 'quantity' => min((int) $l['quantity'], Carts::MAX_QUANTITY)];
            }
            $cart->fill(['items' => $items, 'origin' => 'reorder', 'reorder_of' => $preview['order_id']])->save();

            return $cart;
        });

        $summary = $this->carts->price($cart);
        $ids = [];
        if ($send) {
            $ids = $this->messages->sendSummary($conversationId, $actorId, (string) trans('selling::selling.reorder_intro', [], SellingSettings::current()->language))['message_ids'];
        }

        return ['summary' => $summary, 'skipped' => $skipped, 'message_ids' => $ids];
    }

    /**
     * The stock check at confirmation (#199): each line of an order, the catalogue product it maps to (the chat
     * checkout's reference, else the SKU) and whether that quantity is there: the same answer the customer's yes gets
     * (OrderStock: a store's number counts the order already, a checkout took its own). Lines with no product in the
     * catalogue are `matched: false` (nothing to check).
     *
     * @return array{order_id: string, all_in_stock: bool, lines: list<array<string, mixed>>}
     */
    public function stockCheck(string $orderId): array
    {
        $r = $this->orders->receipt($orderId) ?? throw Problem::notFound();
        $there = $this->stock->lines($orderId);
        $lines = [];
        foreach ($this->lines($r['items']) as $i => $l) {
            $lines[] = [
                'title' => $l['title'], 'variant' => $l['variant'], 'quantity' => $l['quantity'], 'matched' => $l['product_id'] !== null,
                'product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'available' => $l['available'],
                'in_stock' => $l['available'] && ! ($there[$i]['short'] ?? false), 'stock' => $l['stock'],
            ];
        }

        return ['order_id' => $r['id'], 'all_in_stock' => array_filter($lines, fn (array $l): bool => $l['matched'] && ! $l['in_stock']) === [], 'lines' => $lines];
    }

    /**
     * @param  list<array{title: string, variant: string|null, quantity: int, sku: string|null, unit_price: int, total: int, external_id: string|null}>  $items
     * @return list<array{title: string, variant: string|null, quantity: int, then_unit_price: int, product_id: string|null, variant_id: string|null, unit_price: int|null, in_stock: bool, available: bool, stock: int|null}>
     */
    private function lines(array $items): array
    {
        $r = ['items' => $items];
        $refs = [];
        foreach ($r['items'] as $i) {
            $parsed = Checkout::parseReference($i['external_id']);
            if ($parsed !== null) {
                $refs[] = $parsed[0];
            }
        }
        $byId = [];
        foreach ($this->catalog->find($refs) as $p) {
            $byId[$p['id']] = $p;
        }
        $bySku = $this->catalog->bySkus(array_values(array_filter(array_map(fn (array $i): ?string => $i['sku'], $r['items']))));

        $lines = [];
        foreach ($r['items'] as $i) {
            $product = null;
            $variantId = null;
            $parsed = Checkout::parseReference($i['external_id']);
            if ($parsed !== null && isset($byId[$parsed[0]])) {
                $product = $byId[$parsed[0]];
                $variantId = $parsed[1];
            } elseif ($i['sku'] !== null && isset($bySku[mb_strtolower($i['sku'])])) {
                $product = $bySku[mb_strtolower($i['sku'])]['product'];
                $variantId = $bySku[mb_strtolower($i['sku'])]['variant_id'];
            }
            $available = $product !== null && ($variantId === null || ProductCatalog::variant($product, $variantId) !== null) && ProductCatalog::priceOf($product, $variantId) !== null;
            $stock = $product === null ? 0 : ProductCatalog::stockOf($product, $variantId);
            $lines[] = [
                'title' => $i['title'], 'variant' => $i['variant'], 'quantity' => $i['quantity'], 'then_unit_price' => $i['unit_price'],
                'product_id' => $product['id'] ?? null, 'variant_id' => $variantId,
                'unit_price' => $product === null ? null : ProductCatalog::priceOf($product, $variantId),
                'in_stock' => $available && ($stock === null || $stock >= $i['quantity']), 'available' => $available, 'stock' => $product === null ? null : $stock,
            ];
        }

        return $lines;
    }
}
