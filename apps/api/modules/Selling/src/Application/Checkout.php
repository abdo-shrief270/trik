<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\Catalog\BuiltInCatalog;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Orders\Application\ChatOrders;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderTimeline;
use Modules\Selling\Application\Jobs\SendReceipt;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\Selling\Infrastructure\Models\SellingSettings;

/**
 * Checkout (#214): the open cart becomes an order through the Orders module's chat path (RecordOrder: the order number,
 * the contact, the board rules, the risk score and the confirmation engine all apply as for any chat order).
 *
 * One transaction: the cart locked (a second checkout of the same cart is 409 `cart-checked-out`, and the route takes
 * an Idempotency-Key), the cart priced again, built-in stock taken with the products locked (409 `out-of-stock`: all
 * or nothing), the order recorded, the discount's use counted (409 `discount-unavailable` if it ran out meanwhile), the
 * cart closed. The receipt (#217) is queued after commit.
 */
final class Checkout
{
    public function __construct(
        private readonly Carts $carts,
        private readonly BuiltInCatalog $builtIn,
        private readonly ChatOrders $chatOrders,
        private readonly Discounts $discounts,
        private readonly OrderReader $orders,
        private readonly ProductCatalog $catalog,
    ) {}

    /**
     * @return array{order_id: string, number: string, summary: array<string, mixed>}
     *
     * `$version` (a customer's "Confirm order" tap): the Carts::fingerprint() of the summary they were shown; the cart
     * must still price the same (an agent changed a line, a price or the coupon since: 409 `cart-changed`).
     *
     * @throws Problem 404 `cart-not-found`, 409 `cart-not-ready` (with `problems`), `cart-changed`, `out-of-stock`, `discount-unavailable`
     */
    public function checkout(string $cartId, ?string $actorId, ?bool $sendReceipt = null, ?string $version = null): array
    {
        $result = DB::transaction(function () use ($cartId, $actorId, $version): array {
            /** @var Cart|null $cart */
            $cart = Cart::query()->whereKey($cartId)->lockForUpdate()->first();
            if ($cart === null) {
                throw Problem::notFound('cart-not-found', 'This conversation has no open cart.');
            }
            if ($cart->status !== 'open') {
                throw Problem::make(409, 'cart-checked-out', 'This cart was already checked out or closed.', ['order_id' => $cart->order_id]);
            }
            $summary = $this->carts->price($cart);
            if ($version !== null && ! hash_equals(Carts::fingerprint($summary), $version)) {
                throw Problem::make(409, 'cart-changed', 'The cart changed since the customer saw it.');
            }
            if (! $summary['ready']) {
                throw Problem::make(409, 'cart-not-ready', 'The cart can\'t be checked out yet: '.implode(', ', $summary['problems']).'.', ['problems' => $summary['problems']]);
            }

            $stockLines = array_map(fn (array $l): array => ['product_id' => (string) $l['product_id'], 'variant_id' => $l['variant_id'] === null ? null : (string) $l['variant_id'], 'quantity' => (int) $l['quantity']], $summary['lines']);
            $short = $this->builtIn->take($stockLines);
            if ($short !== []) {
                throw Problem::make(409, 'out-of-stock', 'Some items are no longer in stock.', ['items' => $short]);
            }

            $items = array_map(fn (array $l): array => [
                'title' => mb_substr((string) $l['title'], 0, 255),
                'sku' => $l['sku'],
                'variant' => $l['variant_title'],
                'quantity' => (int) $l['quantity'],
                'unit_price' => (int) $l['unit_price'],
                // the catalogue reference (re-order #218 finds the product again from it)
                'external_id' => self::reference((string) $l['product_id'], $l['variant_id'] === null ? null : (string) $l['variant_id']),
            ], $summary['lines']);
            $data = [
                'items' => $items,
                'shipping' => $summary['shipping']['fee'],
                'discount' => $summary['discount']['amount'],
                'payment_method' => $cart->payment_method,
                'note' => $cart->note,
                // the workspace's currency the cart was priced in (#296), not the inbox form's default
                'currency' => $summary['currency'],
            ];
            if ($cart->address !== null) {
                $data['address'] = $cart->address;
            }
            [$order] = $this->chatOrders->create($cart->conversation_id, $cart->contact_id, $data, $actorId);

            $discountId = $summary['discount']['discount_id'];
            if ($discountId !== null) {
                $this->discounts->redeem($discountId, $order->id, $cart->contact_id, $summary['subtotal'], $summary['discount']['free_shipping'] ? 0 : $summary['discount']['amount']);
            }
            OrderTimeline::add($order->id, 'chat_checkout', $actorId, array_filter([
                'cart_id' => $cart->id, 'origin' => $cart->origin, 'discount_code' => $discountId !== null ? $summary['discount']['code'] : null,
                'reorder_of' => $cart->reorder_of,
            ], fn (mixed $v): bool => $v !== null));

            $cart->fill([
                'status' => 'checked_out', 'order_id' => $order->id, 'stock_taken' => true, 'checked_out_at' => now(), 'checked_out_by' => $actorId,
            ])->save();

            return ['order_id' => (string) $order->id, 'number' => (string) $order->number, 'summary' => [...$summary, 'status' => 'checked_out', 'order_id' => $order->id]];
        });

        if ($sendReceipt ?? SellingSettings::current()->receipts_enabled) {
            SendReceipt::dispatch($result['order_id'])->afterCommit();
        }

        return $result;
    }

    /**
     * An order from a chat checkout was cancelled: its built-in stock goes back and its discount use is released, once.
     * What goes back is what the order holds now (#587 follow-up): a line an agent removed or reduced after the checkout
     * gives back only what is left of it, and a line added later (never taken from the stock here) gives nothing; never
     * more than the checkout took. The order's lines are mapped to the catalogue by the checkout's reference, else by
     * SKU (an edit keeps the SKU, not the reference), as a re-order does.
     */
    public function orderCancelled(string $orderId): void
    {
        DB::transaction(function () use ($orderId): void {
            /** @var Cart|null $cart */
            $cart = Cart::query()->where('order_id', $orderId)->lockForUpdate()->first();
            if ($cart !== null && $cart->stock_taken && $cart->stock_returned_at === null) {
                $this->builtIn->giveBack(self::stillHeld($cart->items, $this->heldBy($orderId)));
                $cart->stock_returned_at = now();
                $cart->save();
            }
            $this->discounts->release($orderId);
        });
    }

    /**
     * The order's current lines as catalogue products (lines that map to none are left out).
     *
     * @return list<array{product_id: string, variant_id: string|null, quantity: int}>
     */
    private function heldBy(string $orderId): array
    {
        $items = $this->orders->receipt($orderId)['items'] ?? [];
        $skus = [];
        foreach ($items as $i) {
            if (self::parseReference($i['external_id']) === null && $i['sku'] !== null) {
                $skus[] = $i['sku'];
            }
        }
        $bySku = $skus === [] ? [] : $this->catalog->bySkus($skus);
        $out = [];
        foreach ($items as $i) {
            $ref = self::parseReference($i['external_id']);
            if ($ref === null && $i['sku'] !== null && isset($bySku[mb_strtolower(trim($i['sku']))])) {
                $match = $bySku[mb_strtolower(trim($i['sku']))];
                $ref = [$match['product']['id'], $match['variant_id']];
            }
            if ($ref !== null) {
                $out[] = ['product_id' => $ref[0], 'variant_id' => $ref[1], 'quantity' => (int) $i['quantity']];
            }
        }

        return $out;
    }

    /**
     * The checkout's lines (what was taken), each capped by what the order's current lines hold of that product and
     * variant.
     *
     * @param  list<array<string, mixed>>  $taken  the cart's lines
     * @param  list<array{product_id: string, variant_id: string|null, quantity: int}>  $held
     * @return list<array{product_id: string, variant_id: string|null, quantity: int}>
     */
    public static function stillHeld(array $taken, array $held): array
    {
        $left = [];
        foreach ($held as $line) {
            $key = $line['product_id'].'|'.($line['variant_id'] ?? '');
            $left[$key] = ($left[$key] ?? 0) + max(0, $line['quantity']);
        }
        $out = [];
        foreach ($taken as $line) {
            $productId = (string) $line['product_id'];
            $variantId = isset($line['variant_id']) ? (string) $line['variant_id'] : null;
            $key = $productId.'|'.($variantId ?? '');
            // a variant too long for the reference was stored as the product alone
            $key = isset($left[$key]) || $variantId === null ? $key : $productId.'|';
            $quantity = min((int) $line['quantity'], $left[$key] ?? 0);
            if ($quantity > 0) {
                $out[] = ['product_id' => $productId, 'variant_id' => $variantId, 'quantity' => $quantity];
                $left[$key] -= $quantity;
            }
        }

        return $out;
    }

    /** "<product id>" or "<product id>/<variant id>" (orders_items.external_id holds 100 characters). */
    public static function reference(string $productId, ?string $variantId): string
    {
        $ref = $variantId === null ? $productId : $productId.'/'.$variantId;

        return strlen($ref) <= 100 ? $ref : $productId;
    }

    /** @return array{0: string, 1: string|null}|null the product and variant of a reference() */
    public static function parseReference(?string $ref): ?array
    {
        if ($ref === null || preg_match('/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?:\/(.{1,64}))?$/', $ref, $m) !== 1) {
            return null;
        }

        return [$m[1], $m[2] ?? null];
    }
}
