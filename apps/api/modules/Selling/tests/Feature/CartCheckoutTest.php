<?php

declare(strict_types=1);

use App\Support\Privacy\DataSubject;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Selling\Application\SellingPersonalData;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Domain\WorkspaceRole;

/* The in-chat cart and checkout (#214), discounts (#216), shipping rates (#122), receipts (#217) and re-order (#218). */
beforeEach(function (): void {
    config(['trik.features.chat_commerce' => 'all']);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->fake = app(FakeWhatsApp::class);
    $s = inboxWithConversation('Selling Store');
    $this->ws = $s['workspace'];
    $this->headers = $s['headers'];
    $this->conversation = $s['conversation'];
    $this->number = $s['number'];
});

function sellPost(array $headers, string $path, array $body = []): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 's-'.Str::random(12)])->postJson($path, $body);
}

function sellProduct(array $headers, array $body): string
{
    return (string) sellPost($headers, '/v1/catalog/products', $body)->assertCreated()->json('data.id');
}

function sellAddress(): array
{
    return ['raw' => '12 شارع التحرير، الدقي، الجيزة', 'governorate' => 'GZ', 'area' => 'الدقي', 'street' => 'شارع التحرير', 'building' => '12'];
}

it('prices a cart from the catalogue with the discount and the delivery fee, and checks it out into a chat order', function (): void {
    $shirt = sellProduct($this->headers, ['title' => 'قميص', 'sku' => 'SHIRT-1', 'price' => 30000, 'stock' => 3, 'weight_grams' => 400]);
    $mug = sellProduct($this->headers, ['title' => 'Mug', 'price' => 10000, 'weight_grams' => 700]);
    // delivery: 50 EGP to Giza for 1 kg, 10 EGP per started kg above it; 40 EGP to Dokki; 80 elsewhere
    sellPost($this->headers, '/v1/selling/shipping-rates', ['base_fee' => 8000])->assertCreated();
    sellPost($this->headers, '/v1/selling/shipping-rates', ['governorate' => 'GZ', 'base_fee' => 5000, 'included_grams' => 1000, 'per_kg_fee' => 1000, 'min_days' => 1, 'max_days' => 2])->assertCreated();
    sellPost($this->headers, '/v1/selling/discounts', ['code' => 'eid10', 'name' => 'Eid', 'kind' => 'percent', 'value' => 10, 'max_discount' => 5000, 'usage_limit' => 1])
        ->assertCreated()->assertJsonPath('data.code', 'EID10');

    $base = "/v1/inbox/conversations/{$this->conversation}/cart";
    inboxAs($this->headers)->getJson($base)->assertOk()->assertJsonPath('data', null);
    sellPost($this->headers, "{$base}/items", ['product_id' => $shirt, 'quantity' => 2])->assertOk()->assertJsonPath('data.subtotal', 60000);
    $cart = sellPost($this->headers, "{$base}/items", ['product_id' => $mug])->assertOk()->json('data');
    expect($cart['problems'])->toBe(['needs-address'])->and($cart['ready'])->toBeFalse();

    // stock-aware: only 3 shirts
    sellPost($this->headers, "{$base}/items", ['product_id' => $shirt, 'quantity' => 2])->assertStatus(409)
        ->assertJsonPath('code', 'out-of-stock')->assertJsonPath('available', 3);

    $priced = inboxAs($this->headers)->patchJson($base, ['address' => sellAddress(), 'discount_code' => 'eid10', 'note' => 'بعد العصر'])->assertOk()->json('data');
    // 600 + 100 = 700; 10% = 70, capped at 50; 1.5 kg to Giza: 50 + 10
    expect($priced['subtotal'])->toBe(70000)->and($priced['discount']['amount'])->toBe(5000)
        ->and($priced['shipping'])->toMatchArray(['quoted' => true, 'fee' => 6000, 'min_days' => 1, 'max_days' => 2, 'weight_grams' => 1500, 'address_source' => 'cart'])
        ->and($priced['total'])->toBe(71000)->and($priced['ready'])->toBeTrue();

    $line = $priced['lines'][1]['id'];
    inboxAs($this->headers)->patchJson("{$base}/items/{$line}", ['quantity' => 0])->assertOk()->assertJsonCount(1, 'data.lines');
    sellPost($this->headers, "{$base}/items", ['product_id' => $mug])->assertOk();

    $sentBefore = count($this->fake->sent);
    $done = sellPost($this->headers, "{$base}/checkout")->assertCreated()->json('data');
    expect($done['order']['source'])->toBe('chat')->and($done['order']['total']['amount'])->toBe(71000)
        ->and($done['cart']['status'])->toBe('checked_out');

    $order = inWs($this->ws, fn () => Order::query()->findOrFail($done['order']['id']));
    expect($order->conversation_id)->toBe($this->conversation)->and($order->shipping)->toBe(6000)->and($order->discount)->toBe(5000)
        ->and($order->note)->toBe('بعد العصر')->and($order->deliveryAddress()->governorate?->value)->toBe('GZ');
    $items = inWs($this->ws, fn () => DB::table('orders_items')->where('order_id', $order->id)->orderBy('position')->get(['sku', 'external_id', 'quantity', 'unit_price'])->all());
    expect($items[0]->sku)->toBe('SHIRT-1')->and($items[0]->external_id)->toBe($shirt)->and($items[0]->quantity)->toBe(2);

    // stock taken, the coupon's only use counted, the receipt sent
    expect(inWs($this->ws, fn () => app(ProductCatalog::class)->find([$shirt])[0]['stock']))->toBe(1)
        ->and(inWs($this->ws, fn () => DB::table('selling_discounts')->value('used_count')))->toBe(1);
    $receipt = collect(array_slice($this->fake->sent, $sentBefore))->first(fn (array $s): bool => $s['message'] instanceof TextMessage && str_contains($s['message']->body, '🧾'));
    expect($receipt)->not->toBeNull()->and($receipt['message']->body)->toContain($order->number)->toContain('710');
    expect(inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $order->id)->pluck('type')->all()))->toContain('chat_checkout')->toContain('receipt_sent');

    // the same cart can't be checked out twice; a new cart can't reuse the used-up coupon
    sellPost($this->headers, "{$base}/checkout")->assertNotFound();
    sellPost($this->headers, "{$base}/items", ['product_id' => $mug])->assertOk();
    inboxAs($this->headers)->patchJson($base, ['discount_code' => 'EID10'])->assertOk()->assertJsonPath('data.discount.error', 'discount-used-up');
    sellPost($this->headers, "{$base}/checkout")->assertStatus(409)->assertJsonPath('code', 'cart-not-ready');

    // cancelling the order gives the stock and the coupon's use back
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order->id, OrderStatus::Cancelled, null, 'agent', 'changed mind', CancelReason::CustomerCancelled));
    expect(inWs($this->ws, fn () => app(ProductCatalog::class)->find([$shirt])[0]['stock']))->toBe(3)
        ->and(inWs($this->ws, fn () => DB::table('selling_discounts')->value('used_count')))->toBe(0);
    inboxAs($this->headers)->patchJson($base, ['discount_code' => 'EID10'])->assertOk()->assertJsonPath('data.discount.error', null);
});

it('checks the stock again at checkout, all or nothing', function (): void {
    $p = sellProduct($this->headers, ['title' => 'Lamp', 'price' => 50000, 'stock' => 2]);
    $base = "/v1/inbox/conversations/{$this->conversation}/cart";
    sellPost($this->headers, "{$base}/items", ['product_id' => $p, 'quantity' => 2])->assertOk();
    inboxAs($this->headers)->patchJson($base, ['address' => sellAddress()])->assertOk();
    // sold elsewhere meanwhile
    sellPost($this->headers, "/v1/catalog/products/{$p}/stock", ['set' => 1])->assertOk();
    sellPost($this->headers, "{$base}/checkout")->assertStatus(409)->assertJsonPath('code', 'cart-not-ready')->assertJsonPath('problems', ['out-of-stock']);
    expect(inWs($this->ws, fn () => Order::query()->count()))->toBe(0);
});

it('applies the best automatic discount, free delivery and the per-customer limit', function (): void {
    $p = sellProduct($this->headers, ['title' => 'Bag', 'price' => 100000]);
    sellPost($this->headers, '/v1/selling/shipping-rates', ['governorate' => 'GZ', 'base_fee' => 6000])->assertCreated();
    sellPost($this->headers, '/v1/selling/discounts', ['name' => '5% off', 'kind' => 'percent', 'value' => 5])->assertCreated();
    sellPost($this->headers, '/v1/selling/discounts', ['name' => 'Free delivery', 'kind' => 'free_shipping', 'min_subtotal' => 50000])->assertCreated();
    sellPost($this->headers, '/v1/selling/discounts', ['name' => 'Later', 'kind' => 'fixed', 'value' => 90000, 'starts_at' => now()->addDay()->toIso8601String()])->assertCreated();
    sellPost($this->headers, '/v1/selling/discounts', ['code' => 'ONCE', 'name' => 'Once each', 'kind' => 'fixed', 'value' => 1000, 'per_customer_limit' => 1])->assertCreated();

    $base = "/v1/inbox/conversations/{$this->conversation}/cart";
    sellPost($this->headers, "{$base}/items", ['product_id' => $p])->assertOk();
    $cart = inboxAs($this->headers)->patchJson($base, ['address' => sellAddress()])->assertOk()->json('data');
    // 5% = 50 EGP is worth less than the 60 EGP delivery waived
    expect($cart['discount']['name'])->toBe('Free delivery')->and($cart['shipping']['fee'])->toBe(0)->and($cart['total'])->toBe(100000);

    inboxAs($this->headers)->patchJson($base, ['discount_code' => 'once'])->assertOk()->assertJsonPath('data.total', 105000);
    sellPost($this->headers, "{$base}/checkout", ['send_receipt' => false])->assertCreated();
    sellPost($this->headers, "{$base}/items", ['product_id' => $p])->assertOk();
    inboxAs($this->headers)->patchJson($base, ['discount_code' => 'ONCE'])->assertOk()->assertJsonPath('data.discount.error', 'discount-customer-limit');
    inboxAs($this->headers)->patchJson($base, ['discount_code' => 'NOPE'])->assertOk()->assertJsonPath('data.discount.error', 'discount-not-found');

    // a used discount keeps its code and kind; deleting it archives it
    $once = inboxAs($this->headers)->getJson('/v1/selling/discounts')->assertOk()->collect('data')->firstWhere('code', 'ONCE');
    inboxAs($this->headers)->patchJson("/v1/selling/discounts/{$once['id']}", ['code' => 'TWICE'])->assertStatus(409)->assertJsonPath('code', 'discount-used');
    inboxAs($this->headers)->deleteJson("/v1/selling/discounts/{$once['id']}")->assertNoContent();
    inboxAs($this->headers)->getJson('/v1/selling/discounts?archived=1')->assertOk()->assertJsonCount(4, 'data');
    inboxAs($this->headers)->getJson('/v1/selling/discounts')->assertOk()->assertJsonCount(3, 'data');
    sellPost($this->headers, '/v1/selling/discounts', ['name' => 'Bad', 'kind' => 'percent', 'value' => 150])->assertStatus(422);
    sellPost($this->headers, '/v1/selling/discounts', ['name' => 'x', 'kind' => 'fixed', 'value' => 1, 'used_count' => 0])->assertStatus(422);
});

it('quotes delivery by district, governorate and weight, and refuses places no rate covers', function (): void {
    sellPost($this->headers, '/v1/selling/shipping-rates', ['governorate' => 'GZ', 'base_fee' => 5000, 'included_grams' => 1000, 'per_kg_fee' => 1500, 'free_over' => 200000])->assertCreated();
    sellPost($this->headers, '/v1/selling/shipping-rates', ['governorate' => 'GZ', 'district' => 'GZ.dokki', 'base_fee' => 3000, 'min_days' => 0, 'max_days' => 1])->assertCreated();
    sellPost($this->headers, '/v1/selling/shipping-rates', ['governorate' => 'GZ', 'district' => 'GZ.dokki', 'base_fee' => 1])->assertStatus(409)->assertJsonPath('code', 'shipping-rate-exists');
    sellPost($this->headers, '/v1/selling/shipping-rates', ['governorate' => 'C', 'district' => 'GZ.dokki', 'base_fee' => 1])->assertStatus(422);
    sellPost($this->headers, '/v1/selling/shipping-rates', ['district' => 'GZ.dokki', 'base_fee' => 1])->assertStatus(422);

    $q = fn (array $b): TestResponse => inboxAs($this->headers)->postJson('/v1/selling/shipping/quote', $b);
    $q(['governorate' => 'GZ', 'area' => 'الدقي'])->assertOk()->assertJsonPath('data.fee', 3000)->assertJsonPath('data.district', 'GZ.dokki')->assertJsonPath('data.max_days', 1);
    $q(['governorate' => 'GZ', 'area' => 'Dokki'])->assertOk()->assertJsonPath('data.fee', 3000);
    $q(['governorate' => 'GZ', 'area' => 'الهرم', 'weight_grams' => 2500])->assertOk()->assertJsonPath('data.fee', 8000);
    $q(['governorate' => 'GZ', 'weight_grams' => 2500, 'subtotal' => 200000])->assertOk()->assertJsonPath('data.fee', 0)->assertJsonPath('data.free', true);
    $q(['governorate' => 'ALX'])->assertStatus(422)->assertJsonPath('code', 'shipping-not-covered');
    $q(['governorate' => 'XX'])->assertStatus(422);
});

it('repeats a past order at today\'s prices in one tap', function (): void {
    $p = sellProduct($this->headers, ['title' => 'Coffee', 'sku' => 'COF-1', 'price' => 20000, 'stock' => 10]);
    $gone = sellProduct($this->headers, ['title' => 'Old tea', 'price' => 5000]);
    $base = "/v1/inbox/conversations/{$this->conversation}";
    sellPost($this->headers, "{$base}/cart/items", ['product_id' => $p, 'quantity' => 2])->assertOk();
    sellPost($this->headers, "{$base}/cart/items", ['product_id' => $gone])->assertOk();
    inboxAs($this->headers)->patchJson("{$base}/cart", ['address' => sellAddress()])->assertOk();
    $first = sellPost($this->headers, "{$base}/cart/checkout", ['send_receipt' => false])->assertCreated()->json('data.order.id');

    inboxAs($this->headers)->patchJson("/v1/catalog/products/{$p}", ['price' => 22000])->assertOk();
    inboxAs($this->headers)->deleteJson("/v1/catalog/products/{$gone}")->assertNoContent();

    $preview = inboxAs($this->headers)->getJson("{$base}/reorder")->assertOk()->json('data');
    expect($preview['order_id'])->toBe($first)->and($preview['lines'][0])->toMatchArray(['product_id' => $p, 'then_unit_price' => 20000, 'unit_price' => 22000, 'in_stock' => true])
        ->and($preview['lines'][1]['available'])->toBeFalse();

    $sent = count($this->fake->sent);
    $re = sellPost($this->headers, "{$base}/reorder", ['send' => true])->assertCreated()->json('data');
    expect($re['cart']['origin'])->toBe('reorder')->and($re['cart']['subtotal'])->toBe(44000)->and($re['skipped'])->toHaveCount(1)->and($re['message_ids'])->toHaveCount(1);
    $offer = $this->fake->sent[$sent]['message'];
    expect($offer)->toBeInstanceOf(ButtonsMessage::class)->and(array_key_first($offer->buttons))->toStartWith('trik:s1:checkout:'.$re['cart']['id'].':');
    sellPost($this->headers, "{$base}/reorder")->assertStatus(409)->assertJsonPath('code', 'cart-not-empty');
    sellPost($this->headers, "{$base}/reorder", ['replace' => true])->assertCreated();
});

it('shows and sends an order\'s receipt, and checks its items against the stock', function (): void {
    $p = sellProduct($this->headers, ['title' => 'Scarf', 'sku' => 'SCARF', 'price' => 15000, 'stock' => 1]);
    $base = "/v1/inbox/conversations/{$this->conversation}/cart";
    sellPost($this->headers, "{$base}/items", ['product_id' => $p])->assertOk();
    inboxAs($this->headers)->patchJson($base, ['address' => sellAddress()])->assertOk();
    $order = sellPost($this->headers, "{$base}/checkout", ['send_receipt' => false])->assertCreated()->json('data.order.id');

    inboxAs($this->headers)->getJson("/v1/orders/{$order}/receipt?language=en")->assertOk()
        ->assertJsonPath('data.total', 15000)->assertJsonPath('data.language', 'en')->assertJsonPath('data.lines.0.title', 'Scarf');
    expect(inboxAs($this->headers)->getJson("/v1/orders/{$order}/receipt")->json('data.text'))->toContain('إيصال')->toContain('150 ج.م');
    sellPost($this->headers, "/v1/orders/{$order}/receipt")->assertStatus(202)->assertJsonPath('data.result', 'sent');

    inboxAs($this->headers)->getJson("/v1/orders/{$order}/stock")->assertOk()
        // none left, because this order took the last one: it is there
        ->assertJsonPath('data.lines.0.matched', true)->assertJsonPath('data.lines.0.stock', 0)->assertJsonPath('data.all_in_stock', true);
});

it('keeps carts, discounts, rates, receipts and alerts inside the workspace and behind permissions', function (): void {
    $p = sellProduct($this->headers, ['title' => 'Pen', 'price' => 1000]);
    sellPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/cart/items", ['product_id' => $p])->assertOk();
    $discount = sellPost($this->headers, '/v1/selling/discounts', ['code' => 'MINE', 'name' => 'Mine', 'kind' => 'fixed', 'value' => 100])->json('data.id');
    $rate = sellPost($this->headers, '/v1/selling/shipping-rates', ['base_fee' => 100])->json('data.id');

    $other = inboxWithConversation('Other Seller', '201099999999');
    foreach ([
        ['GET', "/v1/inbox/conversations/{$this->conversation}/cart", []],
        ['PATCH', "/v1/inbox/conversations/{$this->conversation}/cart", ['note' => 'x']],
        ['POST', "/v1/inbox/conversations/{$this->conversation}/cart/items", ['product_id' => $p]],
        ['POST', "/v1/inbox/conversations/{$this->conversation}/cart/checkout", []],
        ['GET', "/v1/inbox/conversations/{$this->conversation}/reorder", []],
        ['PATCH', "/v1/selling/discounts/{$discount}", ['name' => 'x']],
        ['DELETE', "/v1/selling/shipping-rates/{$rate}", []],
        ['GET', "/v1/selling/products/{$p}/availability", []],
    ] as [$method, $path, $body]) {
        inboxAs([...$other['headers'], 'Idempotency-Key' => Str::random(12)])->json($method, $path, $body)->assertNotFound();
    }
    // their own conversation can't take another workspace's product
    sellPost($other['headers'], "/v1/inbox/conversations/{$other['conversation']}/cart/items", ['product_id' => $p])->assertStatus(422);
    // the code is per workspace
    sellPost($other['headers'], '/v1/catalog/products', ['title' => 'Theirs', 'price' => 100])->assertCreated();
    inboxAs($other['headers'])->patchJson("/v1/inbox/conversations/{$other['conversation']}/cart", ['discount_code' => 'MINE'])->assertOk()->assertJsonPath('data.discount.error', 'discount-not-found');

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson("/v1/inbox/conversations/{$this->conversation}/cart")->assertOk();
    sellPost($agent['headers'], '/v1/selling/discounts', ['name' => 'x', 'kind' => 'fixed', 'value' => 1])->assertForbidden();
    sellPost($agent['headers'], '/v1/selling/shipping-rates', ['base_fee' => 1])->assertForbidden();
    inboxAs($agent['headers'])->putJson('/v1/selling/settings', ['receipts_enabled' => false])->assertForbidden();
    $readOnly = teammate($this->ws, WorkspaceRole::ReadOnly);
    inboxAs($readOnly['headers'])->getJson('/v1/selling/discounts')->assertOk();
    sellPost($readOnly['headers'], "/v1/inbox/conversations/{$this->conversation}/cart/items", ['product_id' => $p])->assertForbidden();
    inboxAs($readOnly['headers'])->getJson("/v1/inbox/conversations/{$this->conversation}/cart")->assertForbidden();

    inboxAs($this->headers)->putJson('/v1/selling/settings', ['language' => 'en', 'workspace_id' => $other['workspace']])->assertStatus(422);
    inboxAs($this->headers)->putJson('/v1/selling/settings', ['language' => 'en', 'stock_alert_days' => 14])->assertOk()->assertJsonPath('data.stock_alert_days', 14);
    inboxAs($other['headers'])->getJson('/v1/selling/settings')->assertOk()->assertJsonPath('data.language', 'ar');

    config(['trik.features.chat_commerce' => 'none']);
    inboxAs($this->headers)->getJson("/v1/inbox/conversations/{$this->conversation}/cart")->assertNotFound();
    inboxAs($this->headers)->getJson('/v1/selling/discounts')->assertNotFound();
});

describe('on a second shard', function (): void {
    beforeEach(function (): void {
        useSecondShard();
        config(['shards.placement' => 2]);
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it('runs a checkout on the workspace\'s own shard', function (): void {
        $s = inboxWithConversation('Second Shard Seller', '201077777777');
        expect(shardOf($s['workspace'])->getName())->toBe('shard_2');
        $p = sellProduct($s['headers'], ['title' => 'Shard mug', 'price' => 9000, 'stock' => 4]);
        $base = "/v1/inbox/conversations/{$s['conversation']}/cart";
        sellPost($s['headers'], "{$base}/items", ['product_id' => $p, 'quantity' => 2])->assertOk();
        inboxAs($s['headers'])->patchJson($base, ['address' => sellAddress()])->assertOk();
        $order = sellPost($s['headers'], "{$base}/checkout")->assertCreated()->json('data.order.id');

        // on shard 2 only: the catalog's database (shard 1) has no trace of it
        expect(DB::connection('owner')->table('selling_carts')->where('order_id', $order)->exists())->toBeFalse()
            ->and(inWs($s['workspace'], fn () => Cart::query()->where('order_id', $order)->value('status')))->toBe('checked_out')
            ->and(inWs($s['workspace'], fn () => app(ProductCatalog::class)->find([$p])[0]['stock']))->toBe(2);
    });
});

it('builds a pre-filled checkout link to the connected Shopify store', function (): void {
    [$a, $b] = inWs($this->ws, function (): array {
        $store = (string) Str::uuid7();
        DB::table('commerce_stores')->insert(['id' => $store, 'workspace_id' => $this->ws, 'platform' => 'shopify', 'shop_domain' => 'link-store.myshopify.com', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $ids = [];
        foreach ([['801', '9001'], ['802', '9002']] as [$product, $variant]) {
            $id = (string) Str::uuid7();
            DB::table('commerce_products')->insert(['id' => $id, 'workspace_id' => $this->ws, 'store_id' => $store, 'external_id' => $product, 'title' => "P{$product}", 'price' => 10000, 'currency' => 'EGP',
                'variants' => json_encode([['external_id' => $variant, 'title' => 'Default', 'sku' => null, 'price' => 10000, 'stock' => null]]), 'source_updated_at' => now()]);
            $ids[] = $id;
        }

        return $ids;
    });
    $base = "/v1/inbox/conversations/{$this->conversation}/cart";
    sellPost($this->headers, "{$base}/items", ['product_id' => $a, 'quantity' => 2])->assertOk();
    sellPost($this->headers, "{$base}/items", ['product_id' => $b])->assertOk();
    sellPost($this->headers, "{$base}/checkout-link")->assertOk()->assertJsonPath('data.url', 'https://link-store.myshopify.com/cart/9001:2,9002:1');
    sellPost($this->headers, "{$base}/checkout-link", ['send' => true])->assertOk()->assertJsonCount(1, 'data.message_ids');

    // a built-in product can't go through a store's checkout
    $own = sellProduct($this->headers, ['title' => 'Own', 'price' => 100]);
    sellPost($this->headers, "{$base}/items", ['product_id' => $own])->assertOk();
    sellPost($this->headers, "{$base}/checkout-link")->assertStatus(422)->assertJsonPath('code', 'checkout-link-unsupported');
    inboxAs($this->headers)->putJson('/v1/selling/settings', ['checkout_links_enabled' => false])->assertOk();
    sellPost($this->headers, "{$base}/checkout-link")->assertStatus(409)->assertJsonPath('code', 'checkout-links-disabled');
});

it('exports and redacts a customer\'s carts and alerts in privacy requests', function (): void {
    $p = sellProduct($this->headers, ['title' => 'Gone', 'price' => 100, 'stock' => 0]);
    $q = sellProduct($this->headers, ['title' => 'Here', 'price' => 100]);
    sellPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/cart/items", ['product_id' => $q])->assertOk();
    inboxAs($this->headers)->patchJson("/v1/inbox/conversations/{$this->conversation}/cart", ['address' => sellAddress(), 'note' => 'ring twice'])->assertOk();
    sellPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $p, 'customer_asked' => true])->assertCreated();

    $source = app(SellingPersonalData::class);
    $subject = new DataSubject(phones: ['201012345678']);
    $export = inWs($this->ws, fn () => $source->export($subject));
    expect($export['carts'][0]['note'])->toBe('ring twice')->and($export['stock_alerts'])->toHaveCount(1);
    expect(inWs($this->ws, fn () => $source->redact($subject)))->toBe(2);
    expect(inWs($this->ws, fn () => Cart::query()->sole()->address))->toBeNull()
        ->and(inWs($this->ws, fn () => DB::table('selling_stock_alerts')->value('status')))->toBe('cancelled');
});

it('refuses a stock alert template in a language it isn\'t approved in', function (): void {
    app(FakeWhatsApp::class)->templates['back_soon'] = new Template('back_soon', 'en', 'APPROVED', 'MARKETING', []);
    inboxAs($this->headers)->getJson("/v1/whatsapp/numbers/{$this->number->id}/templates")->assertOk(); // the screen's picker
    $put = fn (array $body) => inboxAs($this->headers)->putJson('/v1/selling/settings', $body);
    // without a language of its own it goes out in the settings' language
    $put(['language' => 'ar', 'back_in_stock_template' => 'back_soon'])->assertUnprocessable()->assertJsonPath('code', 'template-language-not-approved');
    $put(['back_in_stock_template' => 'back_soon', 'back_in_stock_template_language' => 'en'])->assertOk();
});
