<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Addresses\Application\AddressRules;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\ChatOrders;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\Selling\Infrastructure\Models\SellingSettings;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The in-chat cart (#214): one open cart per conversation, filled by an agent from the catalogue or by the customer's
 * taps on product cards and lists. Lines keep only the product, the variant and the quantity: names, prices and stock
 * are read from the catalogue every time the cart is priced, so the customer always sees today's price.
 *
 * Pricing: the subtotal of the lines that can be sold, the discount (#216), the delivery fee from the seller's rates
 * (#122: the cart's address, else the customer's last good address), and what still stops the checkout (`problems`).
 *
 * @phpstan-import-type Row from ProductCatalog
 */
final class Carts
{
    public const MAX_QUANTITY = 1000;

    public function __construct(
        private readonly ProductCatalog $catalog,
        private readonly Discounts $discounts,
        private readonly ShippingRates $shipping,
        private readonly ConversationReader $conversations,
        private readonly ChatOrders $chatOrders,
        private readonly WorkspaceLocale $locale,
        private readonly TenantContext $tenant,
    ) {}

    /** The conversation's customer (404 when the conversation isn't in this workspace). */
    public function contactOf(string $conversationId): string
    {
        return $this->conversations->contactOf($conversationId) ?? throw Problem::notFound();
    }

    public function open(string $conversationId): ?Cart
    {
        /** @var Cart|null $cart */
        $cart = Cart::query()->where('conversation_id', $conversationId)->where('status', 'open')->first();

        return $cart;
    }

    /** The open cart, created when there is none (two taps at once end with the same cart). */
    public function openOrCreate(string $conversationId, string $origin, ?string $actorId): Cart
    {
        $contactId = $this->contactOf($conversationId);
        $cart = $this->open($conversationId);
        if ($cart !== null) {
            return $cart;
        }
        try {
            return DB::transaction(fn (): Cart => Cart::query()->create([
                'conversation_id' => $conversationId, 'contact_id' => $contactId, 'origin' => $origin, 'items' => [], 'created_by' => $actorId,
            ]));
        } catch (UniqueConstraintViolationException) {
            return $this->open($conversationId) ?? throw Problem::conflict('cart-busy', 'The cart is being changed: try again.');
        }
    }

    /**
     * Adds a product (or one of its variants) to the open cart. Stock-aware (#219): a product that can't be sold in this
     * quantity is refused with 409 `out-of-stock`, what is left and in-stock alternatives.
     */
    public function add(string $conversationId, string $productId, ?string $variantId, int $quantity, string $origin, ?string $actorId): Cart
    {
        $quantity = max(1, min($quantity, self::MAX_QUANTITY));
        $product = $this->catalog->find([$productId])[0] ?? throw Problem::invalid(['product_id' => ['No such product for sale in your catalogue.']]);
        if ($variantId === null && $product['variants'] !== [] && count($product['variants']) > 1) {
            throw Problem::unprocessable('variant-required', 'Choose a variant of this product.', ['variants' => array_map(fn (array $v): array => [
                'id' => $v['id'], 'title' => $v['title'], 'price' => $v['price'] ?? $product['price'], 'stock' => $v['stock'],
            ], $product['variants'])]);
        }
        if ($variantId === null && count($product['variants']) === 1 && $product['source'] === 'builtin') {
            $variantId = $product['variants'][0]['id'];
        }
        if ($variantId !== null && ProductCatalog::variant($product, $variantId) === null) {
            throw Problem::invalid(['variant_id' => ['This product has no such variant.']]);
        }
        if (ProductCatalog::priceOf($product, $variantId) === null) {
            throw Problem::unprocessable('product-has-no-price', 'This product has no price: set one in the catalogue (or the store) first.');
        }
        $cart = $this->openOrCreate($conversationId, $origin, $actorId);

        return DB::transaction(function () use ($cart, $product, $productId, $variantId, $quantity): Cart {
            /** @var Cart $cart */
            $cart = Cart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
            $items = $cart->items;
            $index = null;
            foreach ($items as $i => $line) {
                if ($line['product_id'] === $productId && ($line['variant_id'] ?? null) === $variantId) {
                    $index = $i;
                }
            }
            $wanted = min(self::MAX_QUANTITY, ($index === null ? 0 : (int) $items[$index]['quantity']) + $quantity);
            $this->assertInStock($product, $variantId, $wanted);
            if ($index === null) {
                if (count($items) >= Cart::MAX_LINES) {
                    throw Problem::conflict('cart-full', 'A cart has at most '.Cart::MAX_LINES.' lines.');
                }
                $items[] = ['id' => (string) Str::uuid7(), 'product_id' => $productId, 'variant_id' => $variantId, 'quantity' => $wanted];
            } else {
                $line = $items[$index];
                $items[$index] = ['id' => $line['id'], 'product_id' => $line['product_id'], 'variant_id' => $line['variant_id'] ?? null, 'quantity' => $wanted];
            }
            $cart->items = array_values($items);
            $cart->save();

            return $cart;
        });
    }

    /** Sets a line's quantity; 0 removes it. */
    public function setQuantity(string $conversationId, string $lineId, int $quantity): Cart
    {
        $cart = $this->open($conversationId) ?? throw Problem::notFound('cart-not-found', 'This conversation has no open cart.');

        return DB::transaction(function () use ($cart, $lineId, $quantity): Cart {
            /** @var Cart $cart */
            $cart = Cart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
            $items = $cart->items;
            $found = false;
            foreach ($items as $i => $line) {
                if ($line['id'] !== $lineId) {
                    continue;
                }
                $found = true;
                if ($quantity <= 0) {
                    unset($items[$i]);
                } else {
                    $product = $this->catalog->find([$line['product_id']])[0] ?? null;
                    if ($product !== null && $quantity > (int) $line['quantity']) {
                        $this->assertInStock($product, $line['variant_id'] ?? null, $quantity);
                    }
                    $items[$i]['quantity'] = min($quantity, self::MAX_QUANTITY);
                }
            }
            if (! $found) {
                throw Problem::notFound('cart-line-not-found', 'This cart has no such line.');
            }
            $cart->items = array_values($items);
            $cart->save();

            return $cart;
        });
    }

    /** @return array<string, list<mixed>> */
    public static function detailRules(): array
    {
        return [
            'discount_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'payment_method' => ['sometimes', 'in:cod,prepaid'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'address' => ['sometimes', 'nullable', 'array'],
            ...AddressRules::for('address'),
        ];
    }

    /**
     * The checkout details: coupon, payment method, note and the delivery address (null: the customer's last good one).
     *
     * @param  array<string, mixed>  $data  validated with detailRules()
     */
    public function details(string $conversationId, array $data, ?string $actorId): Cart
    {
        $cart = $this->openOrCreate($conversationId, 'agent', $actorId);
        if (array_key_exists('discount_code', $data)) {
            $cart->discount_code = is_string($data['discount_code']) && trim($data['discount_code']) !== '' ? Str::upper(trim($data['discount_code'])) : null;
        }
        if (array_key_exists('payment_method', $data)) {
            $cart->payment_method = (string) $data['payment_method'];
        }
        if (array_key_exists('note', $data)) {
            $cart->note = $data['note'] === null ? null : (string) $data['note'];
        }
        if (array_key_exists('address', $data)) {
            $cart->address = is_array($data['address']) ? Address::fromArray($data['address'])->toArray() : null;
        }
        $cart->save();

        return $cart;
    }

    /** Empties and closes the open cart. */
    public function abandon(string $conversationId): void
    {
        $cart = $this->open($conversationId) ?? throw Problem::notFound('cart-not-found', 'This conversation has no open cart.');
        $cart->status = 'abandoned';
        $cart->save();
    }

    /**
     * The cart priced now.
     *
     * @return array{id: string, conversation_id: string, status: string, origin: string, order_id: string|null, currency: string, lines: list<array<string, mixed>>, subtotal: int, discount: array{code: string|null, name: string|null, amount: int, free_shipping: bool, error: string|null, discount_id: string|null}, shipping: array{quoted: bool, fee: int, min_days: int|null, max_days: int|null, free: bool, weight_grams: int, governorate: string|null, area: string|null, address_source: string|null}, total: int, payment_method: string, note: string|null, address: array<string, string|null>|null, problems: list<string>, ready: bool, updated_at: string}
     */
    public function price(Cart $cart): array
    {
        $settings = SellingSettings::current();
        // the workspace's currency (#296): delivery fees and discounts are in it, and so is the order
        $currency = $this->locale->get($this->tenant->require())['currency'];
        $products = [];
        foreach ($this->catalog->find(array_values(array_unique(array_map(fn (array $l): string => $l['product_id'], $cart->items)))) as $p) {
            $products[$p['id']] = $p;
        }
        $lines = [];
        $subtotal = 0;
        $weight = 0;
        $currencies = [];
        $problems = [];
        foreach ($cart->items as $line) {
            $p = $products[$line['product_id']] ?? null;
            $variantId = $line['variant_id'] ?? null;
            $variant = $p === null || $variantId === null ? null : ProductCatalog::variant($p, $variantId);
            $available = $p !== null && ($variantId === null || $variant !== null);
            $price = $p === null ? null : ProductCatalog::priceOf($p, $variantId);
            $stock = $p === null ? null : ProductCatalog::stockOf($p, $variantId);
            $qty = (int) $line['quantity'];
            $inStock = $available && ($stock === null || $stock >= $qty);
            if (! $available || $price === null) {
                $problems[] = 'unavailable';
            } elseif (! $inStock) {
                $problems[] = 'out-of-stock';
            }
            if ($available && $price !== null) {
                $subtotal += $price * $qty;
                $weight += ($p['weight_grams'] ?? $settings->default_weight_grams) * $qty;
                $currencies[$p['currency'] ?? $currency] = true;
            }
            $lines[] = [
                'id' => $line['id'], 'product_id' => $line['product_id'], 'variant_id' => $variantId,
                'title' => $p['title'] ?? null, 'variant_title' => $variant['title'] ?? null, 'sku' => $variant['sku'] ?? ($p['sku'] ?? null),
                'quantity' => $qty, 'unit_price' => $price, 'total' => $price === null ? null : $price * $qty,
                'available' => $available && $price !== null, 'in_stock' => $inStock, 'stock' => $stock,
                'image_url' => $p['image_url'] ?? null, 'source' => $p['source'] ?? null,
            ];
        }
        if ($cart->items === []) {
            $problems[] = 'cart-empty';
        }
        if (count($currencies) > 1) {
            $problems[] = 'mixed-currency';
        } elseif ($currencies !== [] && array_key_first($currencies) !== $currency) {
            // a store selling in another currency than the workspace's: fees, discounts and the order would mix them
            $problems[] = 'currency-mismatch';
        }

        [$address, $addressSource] = $this->address($cart);
        $shipping = ['quoted' => false, 'fee' => 0, 'min_days' => null, 'max_days' => null, 'free' => false, 'weight_grams' => $weight, 'governorate' => $address->regionCode(), 'area' => $address->area, 'address_source' => $addressSource];
        $quote = null;
        try {
            $quote = $this->shipping->quote($address->regionCode(), $address->area, $weight, $subtotal);
        } catch (Problem) {
            $problems[] = $address->regionCode() === null ? 'needs-address' : 'shipping-not-covered';
        }
        $discount = $this->discounts->evaluate($cart->discount_code, $subtotal, $cart->contact_id, $quote['fee'] ?? 0);
        $discountAmount = $discount['error'] === null ? $discount['amount'] : 0;
        $freeShipping = $discount['error'] === null && $discount['free_shipping'];
        $fee = 0;
        if ($quote !== null) {
            if ($discountAmount > 0) {
                // free delivery above a threshold counts what the customer pays, after the discount
                $quote = $this->shipping->quote($address->regionCode(), $address->area, $weight, $subtotal - $discountAmount);
            }
            $fee = $freeShipping ? 0 : $quote['fee'];
            $shipping = [...$shipping, 'quoted' => $quote['quoted'], 'fee' => $fee, 'min_days' => $quote['min_days'], 'max_days' => $quote['max_days'], 'free' => $quote['quoted'] && $fee === 0];
        }
        if ($discount['error'] !== null) {
            $problems[] = $discount['error'];
        }
        if ($address->regionCode() === null && $address->raw === null && $address->street === null) {
            $problems[] = 'needs-address';
        }
        $problems = array_values(array_unique($problems));

        return [
            'id' => $cart->id, 'conversation_id' => $cart->conversation_id, 'status' => $cart->status, 'origin' => $cart->origin, 'order_id' => $cart->order_id,
            'currency' => $currency, 'lines' => $lines, 'subtotal' => $subtotal,
            'discount' => ['code' => $discount['discount']->code ?? $cart->discount_code, 'name' => $discount['discount']?->name, 'amount' => $discountAmount,
                'free_shipping' => $freeShipping, 'error' => $discount['error'], 'discount_id' => $discount['error'] === null ? $discount['discount']?->id : null],
            'shipping' => $shipping,
            'total' => max(0, $subtotal - $discountAmount + $fee),
            'payment_method' => $cart->payment_method, 'note' => $cart->note, 'address' => $cart->address,
            'problems' => $problems, 'ready' => $problems === [], 'updated_at' => $cart->updated_at->toIso8601String(),
        ];
    }

    /**
     * The version of a priced cart the customer is shown (#214): what they would pay, for what. A "Confirm
     * order" button carries it, and the checkout refuses (409 `cart-changed`) when the cart no longer prices the same.
     *
     * @param  array<string, mixed>  $summary  price()
     */
    public static function fingerprint(array $summary): string
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = $summary['lines'] ?? [];
        /** @var array<string, mixed> $discount */
        $discount = $summary['discount'] ?? [];
        /** @var array<string, mixed> $shipping */
        $shipping = $summary['shipping'] ?? [];

        return substr(hash('sha256', (string) json_encode([
            array_map(fn (array $l): array => [$l['product_id'] ?? null, $l['variant_id'] ?? null, $l['quantity'] ?? null, $l['unit_price'] ?? null], $lines),
            $summary['subtotal'] ?? null, $discount['code'] ?? null, $discount['amount'] ?? null, $discount['free_shipping'] ?? null,
            $shipping['fee'] ?? null, $summary['total'] ?? null, $summary['currency'] ?? null, $summary['payment_method'] ?? null,
        ])), 0, 16);
    }

    /**
     * Where the cart goes: its own address, else the customer's last good address (what a chat order would use).
     *
     * @return array{0: Address, 1: string|null}
     */
    public function address(Cart $cart): array
    {
        if ($cart->address !== null) {
            return [Address::fromArray($cart->address), 'cart'];
        }
        $draft = $this->chatOrders->draft($cart->contact_id);
        if ($draft['address'] === null) {
            return [new Address, null];
        }

        return [Address::fromArray(array_intersect_key($draft['address'], array_flip(['raw', 'country', 'region', 'governorate', 'area', 'street', 'building', 'floor', 'apartment', 'landmark']))), (string) $draft['address_source']];
    }

    /**
     * @param  Row  $product
     *
     * @throws Problem 409 `out-of-stock`
     */
    public function assertInStock(array $product, ?string $variantId, int $quantity): void
    {
        $stock = ProductCatalog::stockOf($product, $variantId);
        if ($stock !== null && $stock < $quantity) {
            throw Problem::make(409, 'out-of-stock', $stock <= 0 ? 'This product is out of stock.' : "Only {$stock} left in stock.", [
                'available' => max(0, $stock),
                'alternatives' => StockReplies::brief($this->catalog->alternatives($product['id'])),
            ]);
        }
    }

    public static function governorate(?string $code): ?Governorate
    {
        return $code === null ? null : Governorate::tryFrom($code);
    }
}
