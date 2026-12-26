<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Commerce\Application\Shopify\ShopifyCatalogMapper;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Application\WorkspaceLocale;

require_once dirname(__DIR__).'/ShopifyHelpers.php';

/* Shopify completion (#116): products, customers, abandoned checkouts, and fulfilment written back. */

beforeEach(function (): void {
    config(['commerce.shopify.client_id' => 'cid', 'commerce.shopify.client_secret' => 'shh', 'trik.features.commerce' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
    $this->store = connectedStore($this->ws, scopes: 'read_orders,write_orders,read_products,read_customers,read_merchant_managed_fulfillment_orders,write_merchant_managed_fulfillment_orders');
    $this->gql = [];
    $this->fulfillmentOrders = [['id' => 'gid://shopify/FulfillmentOrder/1', 'status' => 'OPEN'], ['id' => 'gid://shopify/FulfillmentOrder/2', 'status' => 'CLOSED']];
    $test = $this;
    Http::fake(function (Request $r) use ($test) {
        $q = (string) $r['query'];
        $test->gql[] = [str_contains($q, 'fulfillmentCreate') ? 'fulfillmentCreate' : (str_contains($q, 'fulfillmentOrders') ? 'fulfillmentOrders' : 'other'), $r['variables'] ?? []];

        return gqlResponse(match (true) {
            str_contains($q, 'fulfillmentCreate') => ['fulfillmentCreate' => ['fulfillment' => ['id' => 'gid://shopify/Fulfillment/9'], 'userErrors' => []]],
            str_contains($q, 'fulfillmentOrders') => ['order' => ['fulfillmentOrders' => ['nodes' => $test->fulfillmentOrders]]],
            str_contains($q, 'tagsAdd') => ['tagsAdd' => ['userErrors' => []]],
            str_contains($q, 'tagsRemove') => ['tagsRemove' => ['userErrors' => []]],
            default => [],
        });
    });
});

it('keeps products, customers and abandoned checkouts from webhooks, newest version only', function (): void {
    $product = ['id' => 632910392, 'title' => 'Linen dress', 'status' => 'active', 'handle' => 'linen-dress', 'updated_at' => '2026-12-15T10:00:00+02:00',
        'variants' => [['id' => 808950810, 'title' => 'M', 'sku' => 'LD-M', 'price' => '475.00', 'inventory_quantity' => 4]], 'image' => ['src' => 'https://cdn.shopify.com/x.jpg']];
    shopifyHook('products/create', $product)->assertOk();
    shopifyHook('products/update', [...$product, 'title' => 'Older title', 'updated_at' => '2026-12-14T10:00:00+02:00'])->assertOk();
    shopifyHook('customers/create', ['id' => 207119551, 'first_name' => 'منى', 'last_name' => 'عادل', 'phone' => '+201012345678', 'email' => 'mona@example.com', 'orders_count' => 2, 'updated_at' => '2026-12-15T10:00:00+02:00'])->assertOk();
    shopifyHook('checkouts/create', ['id' => 1, 'token' => 'chk-abc', 'phone' => '01012345678', 'total_price' => '475.00', 'currency' => 'EGP', 'abandoned_checkout_url' => 'https://'.SHOP.'/recover/abc',
        'line_items' => [['title' => 'Linen dress', 'quantity' => 1, 'price' => '475.00', 'sku' => 'LD-M']], 'updated_at' => '2026-12-15T10:00:00+02:00'])->assertOk();

    inWs($this->ws, function (): void {
        expect(DB::table('commerce_products')->value('title'))->toBe('Linen dress')
            ->and(DB::table('commerce_products')->value('price'))->toBe(47500)
            ->and(DB::table('commerce_customers')->value('phone'))->toBe('201012345678')
            ->and(DB::table('commerce_carts')->value('status'))->toBe('open')
            ->and(app(ProductCatalog::class)->search('linen')[0]['title'])->toBe('Linen dress');
    });

    // the checkout became an order: the cart is no longer abandoned
    shopifyHook('orders/create', webhookOrder(['checkout_token' => 'chk-abc']))->assertOk();
    expect(inWs($this->ws, fn () => DB::table('commerce_carts')->value('status')))->toBe('completed');

    // another workspace sees none of it
    $other = ownerWithWorkspace('Other');
    expect(inWs($other['workspace'], fn () => DB::table('commerce_products')->count()))->toBe(0);
});

it('reads a dinar shop\'s products and checkouts in fils, and shows them in dinars', function (): void {
    app(WorkspaceLocale::class)->update($this->ws, ['currency' => 'KWD'], null);
    shopifyHook('products/create', ['id' => 77, 'title' => 'Dates box', 'status' => 'active', 'updated_at' => '2026-12-15T10:00:00+02:00',
        'variants' => [['id' => 78, 'title' => 'M', 'sku' => 'DB', 'price' => '12.345', 'inventory_quantity' => 4]]])->assertOk();
    shopifyHook('checkouts/create', ['id' => 2, 'token' => 'chk-kwd', 'phone' => '01012345678', 'total_price' => '12.345', 'currency' => 'KWD',
        'line_items' => [['title' => 'Dates box', 'quantity' => 1, 'price' => '12.345']], 'updated_at' => '2026-12-15T10:00:00+02:00'])->assertOk();

    shopifyHook('customers/create', ['id' => 5, 'first_name' => 'Fahad', 'phone' => '+201012345678', 'total_spent' => '12.345', 'currency' => 'KWD', 'updated_at' => '2026-12-15T10:00:00+02:00'])->assertOk();
    expect(inWs($this->ws, fn () => DB::table('commerce_customers')->value('total_spent')))->toBe(12345);
    $found = inWs($this->ws, fn () => app(ProductCatalog::class)->search('dates')[0]);
    expect($found)->toMatchArray(['price' => 12345, 'currency' => 'KWD'])->and($found['variants'][0]['price'])->toBe(12345)
        ->and(inWs($this->ws, fn () => DB::table('commerce_carts')->value('total')))->toBe(12345);
});

it('shows a store\'s product without a currency in the workspace\'s, not in pounds', function (): void {
    app(WorkspaceLocale::class)->update($this->ws, ['currency' => 'SAR'], null);
    shopifyHook('products/create', ['id' => 79, 'title' => 'Oud', 'status' => 'active', 'updated_at' => '2026-12-15T10:00:00+02:00', 'variants' => [['id' => 80, 'title' => 'M', 'price' => '49.50']]])->assertOk();
    inWs($this->ws, fn () => DB::table('commerce_products')->update(['currency' => null])); // synced before Trik kept it, or a WooCommerce one

    expect(inWs($this->ws, fn () => app(ProductCatalog::class)->search('oud')[0]['currency']))->toBe('SAR');
    inboxAs($this->owner['headers'])->getJson('/v1/catalog/products')->assertOk()->assertJsonPath('data.0.currency', 'SAR');
});

it('marks the order fulfilled in Shopify with its tracking number, only when the seller opted in', function (): void {
    shopifyHook('orders/create', webhookOrder())->assertOk();
    $order = inWs($this->ws, fn () => Order::query()->sole());
    $ship = function () use ($order): void {
        inWs($this->ws, function () use ($order): void {
            $manage = app(ManageOrder::class);
            $manage->moveById($order->id, OrderStatus::Confirmed, null, 'agent');
            $manage->setTracking($order->id, 'Bosta', 'BST-123', 'https://bosta.co/t/BST-123', null);
            $manage->moveById($order->id, OrderStatus::Shipped, null, 'agent');
        });
    };

    $ship();
    expect(collect($this->gql)->pluck(0)->all())->not->toContain('fulfillmentCreate');

    inboxAs($this->owner['headers'])->patchJson("/v1/commerce/stores/{$this->store->id}", ['settings' => ['write_fulfillment' => true]])->assertOk();
    inWs($this->ws, fn () => Order::query()->whereKey($order->id)->update(['status' => 'new']));
    $this->gql = [];
    $ship();

    $create = collect($this->gql)->firstWhere(0, 'fulfillmentCreate');
    expect($create[1]['fulfillment'])->toBe([
        'lineItemsByFulfillmentOrder' => [['fulfillmentOrderId' => 'gid://shopify/FulfillmentOrder/1']],
        'trackingInfo' => ['number' => 'BST-123', 'url' => 'https://bosta.co/t/BST-123', 'company' => 'Bosta'],
        'notifyCustomer' => false,
    ]);
});

it('never calls out of stock what Shopify does not count, or sells without stock on purpose', function (): void {
    $variant = fn (int $id, int $quantity, string $policy = 'deny'): array => ['id' => $id, 'title' => 'V'.$id, 'sku' => 'V-'.$id, 'price' => '10.00', 'inventory_quantity' => $quantity, 'inventory_policy' => $policy];
    $product = fn (int $minute, array $variants): array => ['id' => 5, 'title' => 'Bag', 'status' => 'active', 'updated_at' => now()->addMinutes($minute)->toIso8601String(), 'variants' => $variants];
    $stock = fn (): array => inWs($this->ws, fn (): array => [DB::table('commerce_products')->value('stock'), ...array_map(fn (array $v): array => [$v['stock'], $v['tracked']], json_decode((string) DB::table('commerce_products')->value('variants'), true))]);

    shopifyHook('products/create', $product(0, [$variant(1, 0), $variant(2, -3, 'continue')]))->assertOk();
    expect($stock())->toBe([null, [0, null], [null, null]]);
    // a number that moves is counted; a webhook never takes back what is known
    shopifyHook('products/update', $product(1, [$variant(1, 4)]))->assertOk();
    shopifyHook('products/update', $product(2, [$variant(1, 4)]))->assertOk();
    expect($stock())->toBe([4, [4, true]]);

    $node = app(ShopifyCatalogMapper::class)->productNode(['legacyResourceId' => '6', 'title' => 'Card', 'updatedAt' => '2026-12-15T10:00:00Z', 'variants' => ['nodes' => [
        ['legacyResourceId' => '61', 'title' => 'Default Title', 'sku' => 'CARD', 'price' => '5.00', 'inventoryQuantity' => 0, 'inventoryPolicy' => 'DENY', 'inventoryItem' => ['tracked' => false]]]]], 'EGP');
    expect($node->stock)->toBeNull()->and($node->variants[0])->toMatchArray(['stock' => null, 'tracked' => false]);
});
