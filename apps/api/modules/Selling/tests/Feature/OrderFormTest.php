<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Payments\Application\DepositGateways;
use Modules\Payments\Infrastructure\Gateways\FakeDepositGateway;
use Modules\Selling\Application\Jobs\AskFormDeposit;
use Modules\Selling\Application\OrderForm;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Domain\WorkspaceRole;

/* The order form inside a chat (#112): prices from Trik, sold out as a warning, one form one order, one message. */

beforeEach(function (): void {
    config(['trik.features.chat_commerce' => 'all', 'trik.features.deposits' => 'all', 'trik.features.risk' => 'all']);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->fake = app(FakeWhatsApp::class);
    $s = inboxWithConversation('Form Store');
    $this->ws = $s['workspace'];
    $this->headers = $s['headers'];
    $this->conversation = $s['conversation'];
    $this->number = $s['number'];
    $this->base = "/v1/inbox/conversations/{$this->conversation}/order-form";
});

function formPost(array $headers, string $path, array $body = [], ?string $key = null): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => $key ?? 'f-'.Str::random(12)])->postJson($path, $body);
}

function formProduct(array $headers, array $body): array
{
    return formPost($headers, '/v1/catalog/products', $body)->assertCreated()->json('data');
}

function formDress(array $headers): array
{
    return formProduct($headers, ['title' => 'فستان كتان', 'price' => 119000, 'variants' => [
        ['title' => 'بيج · S', 'stock' => 4], ['title' => 'بيج · M', 'sku' => 'DR-M', 'stock' => 1], ['title' => 'بيج · L', 'stock' => 0], ['title' => 'أسود · M', 'price' => 125000, 'stock' => 2],
    ]]);
}

function maadi(): array
{
    return ['governorate' => 'C', 'area' => 'المعادي', 'street' => 'شارع 9', 'building' => '14', 'floor' => '3'];
}

/** Prices the form and sends it as the agent saw it. */
function sendForm(array $headers, string $base, array $form, array $extra = [], ?string $key = null): TestResponse
{
    $quote = formPost($headers, "{$base}/quote", $form)->assertOk()->json('data');

    return formPost($headers, $base, [...$form, 'form_id' => (string) Str::uuid7(), 'version' => $quote['version'], ...$extra], $key);
}

function stockNow(string $ws, string $product, ?string $variant = null): ?int
{
    return inWs($ws, fn (): ?int => ProductCatalog::stockOf(app(ProductCatalog::class)->find([$product])[0], $variant));
}

function askConfirmations(array $headers): void
{
    inboxAs($headers)->putJson('/v1/confirmation/settings', ['enabled' => true, 'template_name' => 'order_confirmation', 'template_language' => 'ar',
        'reminder_after_minutes' => 120, 'max_reminders' => 1, 'escalate_after_minutes' => 120])->assertOk();
}

/** @return list<string> */
function historyOf(string $ws, string $order): array
{
    return inWs($ws, fn (): array => DB::table('orders_events')->where('order_id', $order)->orderBy('created_at')->pluck('type')->all());
}

it('prices real products with the delivery rate, takes the stock and asks the customer once', function (): void {
    askConfirmations($this->headers);
    $dress = formDress($this->headers);
    $scarf = formProduct($this->headers, ['title' => 'طرحة شيفون', 'price' => 18000]);
    formPost($this->headers, '/v1/selling/shipping-rates', ['governorate' => 'C', 'base_fee' => 6000, 'min_days' => 1, 'max_days' => 2])->assertCreated();
    $medium = $dress['variants'][1]['id'];

    $start = inboxAs($this->headers)->getJson($this->base)->assertOk()->json('data');
    expect($start['catalogue'])->toBe(['available' => true, 'has_products' => true, 'can_add' => true])
        ->and($start['payments'])->toBe(['cod', 'deposit', 'paid'])->and($start['confirmation'])->toBe(['asks' => true, 'reason' => null])->and($start['customer_name'])->toBe('Mona');

    $form = ['items' => [['product_id' => $dress['id'], 'variant_id' => $medium, 'quantity' => 1], ['product_id' => $scarf['id'], 'quantity' => 2]],
        'address' => maadi(), 'discount' => 5000, 'shipping' => 99, 'payment' => 'cod'];
    $quote = formPost($this->headers, "{$this->base}/quote", $form)->assertOk()->json('data');
    // 1,190 + 2 x 180 = 1,550; delivery 60 from the rate (the typed 99 isn't used); 50 off
    expect($quote['subtotal'])->toBe(155000)->and($quote['shipping'])->toBe(['source' => 'rate', 'reason' => null, 'fee' => 6000, 'min_days' => 1, 'max_days' => 2])
        ->and($quote['total'])->toBe(156000)->and($quote['collect'])->toBe(156000)->and($quote['ready'])->toBeTrue()->and($quote['short'])->toBeFalse()
        ->and($quote['lines'][0])->toMatchArray(['title' => 'فستان كتان', 'variant' => 'بيج · M', 'unit_price' => 119000, 'stock' => 1, 'short' => 0, 'source' => 'builtin'])
        ->and($quote['risk'])->toHaveKeys(['score', 'threshold', 'flagged']);

    $sent = count($this->fake->sent);
    $done = sendForm($this->headers, $this->base, $form, ['note' => 'كلموها بعد العصر'])->assertCreated()->json('data');
    expect($done['repeated'])->toBeFalse()->and($done['deposit'])->toBeNull()->and($done['order']['total']['amount'])->toBe(156000)
        ->and($done['order']['cod_amount']['amount'])->toBe(156000)->and($done['order']['note'])->toBe('كلموها بعد العصر')->and($done['order']['checks'])->toBe([])
        ->and($done['confirmation']['asks'])->toBeTrue()->and($done['confirmation']['reminder_at'])->not->toBeNull();
    expect(strtotime($done['confirmation']['call_at']) - strtotime($done['confirmation']['reminder_at']))->toBe(7200);
    expect(stockNow($this->ws, $dress['id'], $medium))->toBe(0);

    $messages = array_slice($this->fake->sent, $sent);
    expect($messages)->toHaveCount(1)->and($messages[0]['message'])->toBeInstanceOf(TemplateMessage::class);
    $items = inWs($this->ws, fn () => DB::table('orders_items')->where('order_id', $done['order']['id'])->orderBy('position')->get(['external_id', 'sku'])->all());
    expect($items[0]->external_id)->toBe($dress['id'].'/'.$medium)->and($items[0]->sku)->toBe('DR-M');

    // who gave the discount, and how much
    $event = inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $done['order']['id'])->where('type', 'discount_typed')->first());
    expect(json_decode($event->data, true))->toBe(['amount' => 5000, 'currency' => 'EGP'])->and($event->actor_id)->not->toBeNull();
    expect(historyOf($this->ws, $done['order']['id']))->not->toContain('shipping_typed')->not->toContain('sold_without_stock');

    // cancelled: the piece goes back, once
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($done['order']['id'], OrderStatus::Cancelled, null, 'agent'));
    expect(stockNow($this->ws, $dress['id'], $medium))->toBe(1);
});

it('sells what ran out only knowingly, keeps that on the order, and gives back only what it took', function (): void {
    $dress = formDress($this->headers);
    $medium = $dress['variants'][1]['id'];
    $form = ['items' => [['product_id' => $dress['id'], 'variant_id' => $medium, 'quantity' => 3]], 'address' => maadi(), 'shipping' => 6000];

    $quote = formPost($this->headers, "{$this->base}/quote", $form)->assertOk()->json('data');
    expect($quote['short'])->toBeTrue()->and($quote['ready'])->toBeTrue()->and($quote['lines'][0]['short'])->toBe(2)
        ->and(array_column($quote['lines'][0]['swaps'], 'title'))->toBe(['بيج · S', 'أسود · M'])->and($quote['total'])->toBe(363000);

    sendForm($this->headers, $this->base, $form)->assertStatus(409)->assertJsonPath('code', 'out-of-stock')->assertJsonPath('quote.short', true);
    expect(stockNow($this->ws, $dress['id'], $medium))->toBe(1)->and(inWs($this->ws, fn () => Order::query()->count()))->toBe(0);

    $done = sendForm($this->headers, $this->base, $form, ['sell_without_stock' => true])->assertCreated()->json('data');
    $id = $done['order']['id'];
    expect($done['order']['checks'])->toBe(['sold_without_stock'])->and(stockNow($this->ws, $dress['id'], $medium))->toBe(0)
        ->and(inWs($this->ws, fn () => Order::query()->findOrFail($id)->stock_accepted_at))->not->toBeNull();
    $event = inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $id)->where('type', 'sold_without_stock')->value('data'));
    expect(json_decode($event, true)['items'])->toEqual([['title' => 'فستان كتان', 'variant' => 'بيج · M', 'quantity' => 3, 'missing' => 2]]);

    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($id, OrderStatus::Cancelled, null, 'agent'));
    expect(stockNow($this->ws, $dress['id'], $medium))->toBe(1); // one was taken, not three
});

it('counts two lines of one size together', function (): void {
    $dress = formDress($this->headers);
    $black = $dress['variants'][3]['id'];
    $line = ['product_id' => $dress['id'], 'variant_id' => $black, 'quantity' => 1];
    $quote = formPost($this->headers, "{$this->base}/quote", ['items' => [$line, $line, $line], 'shipping' => 0])->json('data');
    expect(array_column($quote['lines'], 'short'))->toBe([0, 0, 1])->and($quote['subtotal'])->toBe(375000);
    sendForm($this->headers, $this->base, ['items' => [$line, $line, $line], 'shipping' => 0], ['sell_without_stock' => true])->assertCreated();
    expect(stockNow($this->ws, $dress['id'], $black))->toBe(0);
});

it('shows a change before it saves anything', function (): void {
    $scarf = formProduct($this->headers, ['title' => 'طرحة', 'price' => 18000, 'stock' => 2]);
    $form = ['items' => [['product_id' => $scarf['id'], 'quantity' => 2]], 'shipping' => 5000];
    $old = formPost($this->headers, "{$this->base}/quote", $form)->json('data.version');
    inboxAs($this->headers)->patchJson("/v1/catalog/products/{$scarf['id']}", ['price' => 20000])->assertOk();

    formPost($this->headers, $this->base, [...$form, 'form_id' => (string) Str::uuid7(), 'version' => $old])->assertStatus(409)
        ->assertJsonPath('code', 'order-form-changed')->assertJsonPath('quote.subtotal', 40000);

    // somebody else took one meanwhile: agreeing to sell without stock before it ran out is not an answer to this
    $seen = formPost($this->headers, "{$this->base}/quote", $form)->json('data.version');
    formPost($this->headers, "/v1/catalog/products/{$scarf['id']}/stock", ['set' => 1])->assertOk();
    formPost($this->headers, $this->base, [...$form, 'form_id' => (string) Str::uuid7(), 'version' => $seen, 'sell_without_stock' => true])->assertStatus(409)
        ->assertJsonPath('code', 'order-form-changed')->assertJsonPath('quote.lines.0.short', 1);
    expect(inWs($this->ws, fn () => Order::query()->count()))->toBe(0)->and(stockNow($this->ws, $scarf['id']))->toBe(1);
});

it('makes one order of one form, whatever is sent again', function (): void {
    askConfirmations($this->headers);
    $scarf = formProduct($this->headers, ['title' => 'طرحة', 'price' => 18000, 'stock' => 9]);
    $form = ['items' => [['product_id' => $scarf['id'], 'quantity' => 2]], 'shipping' => 5000];
    $id = (string) Str::uuid7();
    $first = sendForm($this->headers, $this->base, $form, ['form_id' => $id], 'key-1')->assertCreated()->json('data');
    $sent = count($this->fake->sent);

    // the answer was lost: another key, then another content
    $again = sendForm($this->headers, $this->base, $form, ['form_id' => strtoupper($id)], 'key-2')->assertCreated()->json('data');
    $changed = sendForm($this->headers, $this->base, [...$form, 'discount' => 1000], ['form_id' => $id], 'key-3')->assertCreated()->json('data');
    expect([$again['repeated'], $changed['repeated']])->toBe([true, true])->and($again['order']['id'])->toBe($first['order']['id'])
        ->and($changed['order']['total']['amount'])->toBe($first['order']['total']['amount']);
    expect(inWs($this->ws, fn () => Order::query()->count()))->toBe(1)->and(stockNow($this->ws, $scarf['id']))->toBe(7)->and(count($this->fake->sent))->toBe($sent);
});

it('asks for the deposit with the order, in one message, and never twice', function (): void {
    askConfirmations($this->headers);
    inboxAs($this->headers)->putJson('/v1/confirmation/settings', ['enabled' => true, 'template_name' => 'order_confirmation', 'template_language' => 'ar',
        'deposits' => ['mode' => 'percent', 'value' => 20, 'methods' => ['manual'], 'instructions' => 'InstaPay: shop@instapay', 'expiry_hours' => 24]])->assertOk();
    $form = ['items' => [['title' => 'فستان', 'variant' => 'M', 'unit_price' => 155000, 'quantity' => 1]], 'shipping' => 6000, 'discount' => 5000, 'payment' => 'deposit'];

    $quote = formPost($this->headers, "{$this->base}/quote", $form)->json('data');
    expect($quote['deposit'])->toBe(['amount' => 31200, 'rest' => 124800, 'suggested' => 31200, 'method' => 'manual', 'instructions' => true])->and($quote['collect'])->toBe(124800);

    $sent = count($this->fake->sent);
    $id = (string) Str::uuid7();
    $done = sendForm($this->headers, $this->base, [...$form, 'deposit' => 30000], ['form_id' => $id])->assertCreated()->json('data');
    expect($done['order']['status'])->toBe('awaiting_deposit')->and($done['order']['deposit'])->toMatchArray(['status' => 'requested', 'due' => ['amount' => 30000, 'currency' => 'EGP']])
        ->and($done['deposit']['message'])->toBe('sent')->and($done['deposit_failed'])->toBeFalse();
    $messages = array_slice($this->fake->sent, $sent);
    expect($messages)->toHaveCount(1)->and($messages[0]['message'])->toBeInstanceOf(TextMessage::class)->and($messages[0]['message']->body)->toContain('300')->toContain('shop@instapay')->toContain($done['order']['number']);
    expect(inWs($this->ws, fn () => DB::table('confirmation_runs')->count()))->toBe(0);

    sendForm($this->headers, $this->base, [...$form, 'deposit' => 30000], ['form_id' => $id])->assertCreated()->assertJsonPath('data.repeated', true)->assertJsonPath('data.deposit.id', $done['deposit']['id'])
        ->assertJsonPath('data.deposit.message', 'sent');
    expect(array_slice($this->fake->sent, $sent))->toHaveCount(1);

    // more than the order costs
    formPost($this->headers, "{$this->base}/quote", [...$form, 'deposit' => 900000])->assertJsonPath('data.problems', ['deposit-too-large']);
});

it('falls back to a transfer when the gateway makes no link, and the order is there either way', function (): void {
    config(['trik.features.deposit_links' => 'all']);
    inboxAs($this->headers)->putJson('/v1/confirmation/settings', ['deposits' => ['mode' => 'fixed', 'value' => 20000, 'methods' => ['link', 'manual'], 'instructions' => 'InstaPay', 'expiry_hours' => 24]])->assertOk();
    expect(inWs($this->ws, fn () => app(DepositGateways::class)->forLinks($this->ws)))->toBeInstanceOf(FakeDepositGateway::class);
    // a gateway account whose key can't be read any more
    config(['trik.features.payment_links' => 'all']);
    formPost($this->headers, '/v1/payments/accounts', ['provider' => 'fake', 'credentials' => ['api_key' => 'fake-pay-key-1234']])->assertCreated();
    inWs($this->ws, fn () => DB::table('payments_accounts')->update(['credentials' => 'nobody reads this']));

    $done = sendForm($this->headers, $this->base, ['items' => [['title' => 'فستان', 'unit_price' => 90000, 'quantity' => 1]], 'shipping' => 0, 'payment' => 'deposit'])->assertCreated()->json('data');
    expect($done['deposit']['method'])->toBe('manual')->and($done['order']['status'])->toBe('awaiting_deposit');
});

it('sends nothing for a paid order', function (): void {
    askConfirmations($this->headers);
    $sent = count($this->fake->sent);
    $done = sendForm($this->headers, $this->base, ['items' => [['title' => 'فستان', 'unit_price' => 90000, 'quantity' => 1]], 'shipping' => 5000, 'payment' => 'paid'])->assertCreated()->json('data');
    expect($done['order']['payment_method'])->toBe('prepaid')->and($done['order']['cod_amount']['amount'])->toBe(0)->and($done['confirmation']['asks'])->toBeFalse()
        ->and($done['confirmation']['reminder_at'])->toBeNull()->and(count($this->fake->sent))->toBe($sent);
});

it('works with typed lines and a typed fee where selling in chat and deposits are off', function (): void {
    $dress = formDress($this->headers);
    config(['trik.features.chat_commerce' => 'none', 'trik.features.deposits' => 'none', 'trik.features.risk' => 'none']);

    inboxAs($this->headers)->getJson($this->base)->assertOk()->assertJsonPath('data.catalogue.available', false)->assertJsonPath('data.rates.available', false)
        ->assertJsonPath('data.payments', ['cod', 'paid'])->assertJsonPath('data.confirmation', ['asks' => false, 'reason' => 'off']);
    $form = ['items' => [['title' => 'فستان', 'unit_price' => 90000, 'quantity' => 1]], 'address' => maadi()];
    $quote = formPost($this->headers, "{$this->base}/quote", $form)->json('data');
    expect($quote['problems'])->toBe(['needs-fee'])->and($quote['shipping'])->toMatchArray(['source' => 'missing', 'reason' => 'off', 'fee' => null])->and($quote['risk'])->toBeNull();
    sendForm($this->headers, $this->base, $form)->assertStatus(409)->assertJsonPath('code', 'order-form-not-ready');

    $done = sendForm($this->headers, $this->base, [...$form, 'shipping' => 9000])->assertCreated()->json('data');
    expect($done['order']['shipping']['amount'])->toBe(9000);
    $event = inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $done['order']['id'])->where('type', 'shipping_typed')->value('data'));
    expect(json_decode($event, true))->toEqual(['amount' => 9000, 'currency' => 'EGP', 'reason' => 'off']);

    // a product can't be named without the catalogue, nor a deposit asked for
    formPost($this->headers, "{$this->base}/quote", ['items' => [['product_id' => $dress['id'], 'quantity' => 1]], 'shipping' => 0])->assertJsonPath('data.problems', ['unavailable']);
    formPost($this->headers, "{$this->base}/quote", [...$form, 'shipping' => 0, 'payment' => 'deposit'])->assertJsonPath('data.problems', ['deposit-unavailable']);
});

it('wants a typed fee only where no rate covers the place', function (): void {
    formPost($this->headers, '/v1/selling/shipping-rates', ['governorate' => 'C', 'base_fee' => 6000])->assertCreated();
    $line = ['title' => 'فستان', 'unit_price' => 90000, 'quantity' => 1];
    $siwa = ['governorate' => 'MT', 'area' => 'سيوة', 'street' => 'شارع السوق'];
    formPost($this->headers, "{$this->base}/quote", ['items' => [$line], 'address' => $siwa])->assertJsonPath('data.shipping.reason', 'not-covered')->assertJsonPath('data.ready', false);
    formPost($this->headers, "{$this->base}/quote", ['items' => [$line], 'address' => $siwa, 'shipping' => 15000])->assertJsonPath('data.shipping.source', 'typed')->assertJsonPath('data.total', 105000)->assertJsonPath('data.ready', true);
    formPost($this->headers, "{$this->base}/quote", ['items' => [$line]])->assertJsonPath('data.shipping.reason', 'no-address');
});

it('refuses forged prices and fields, other shops\' products, and people who may not', function (): void {
    $scarf = formProduct($this->headers, ['title' => 'طرحة', 'price' => 18000]);
    formPost($this->headers, "{$this->base}/quote", ['items' => [['product_id' => $scarf['id'], 'unit_price' => 1, 'quantity' => 1]]])->assertStatus(422);
    formPost($this->headers, "{$this->base}/quote", ['items' => [['product_id' => $scarf['id'], 'total' => 1, 'quantity' => 1]]])->assertStatus(422);
    formPost($this->headers, "{$this->base}/quote", ['items' => [['product_id' => $scarf['id'], 'quantity' => 1]], 'total' => 1])->assertStatus(422);
    formPost($this->headers, "{$this->base}/quote", ['items' => [['quantity' => 1]]])->assertStatus(422);
    formPost($this->headers, "{$this->base}/quote", ['items' => [['title' => 'x', 'unit_price' => 100, 'quantity' => 1]], 'shipping' => 0, 'discount' => 101])->assertJsonPath('data.problems', ['discount-too-large']);

    $other = ownerWithWorkspace('Other Store');
    $theirs = formProduct($other['headers'], ['title' => 'سر', 'price' => 100]);
    formPost($this->headers, "{$this->base}/quote", ['items' => [['product_id' => $theirs['id'], 'quantity' => 1]], 'shipping' => 0])->assertJsonPath('data.problems', ['unavailable'])->assertJsonPath('data.lines.0.title', null);
    inboxAs($other['headers'])->getJson($this->base)->assertNotFound();
    formPost($other['headers'], "{$this->base}/quote", ['items' => []])->assertNotFound();
    formPost($other['headers'], $this->base, ['items' => [['title' => 'x', 'unit_price' => 100, 'quantity' => 1]], 'form_id' => (string) Str::uuid7(), 'version' => 'x'])->assertNotFound();

    // a role of the shop's own that takes orders but doesn't see the catalogue learns no price from it
    $seller = teammate($this->ws, WorkspaceRole::Agent);
    $role = inboxAs($this->headers)->postJson('/v1/workspace/roles', ['name' => 'Order takers', 'permissions' => ['inbox.conversations.view', 'orders.orders.create']])->assertCreated()->json('data.id');
    inboxAs($this->headers)->patchJson("/v1/workspace/members/{$seller['user']->id}", ['role' => 'custom', 'custom_role_id' => $role])->assertOk();
    formPost($seller['headers'], "{$this->base}/quote", ['items' => [['product_id' => $scarf['id'], 'quantity' => 1]], 'shipping' => 0])->assertOk()->assertJsonPath('data.problems', ['unavailable'])->assertJsonPath('data.lines.0.title', null);

    $reader = teammate($this->ws, WorkspaceRole::ReadOnly);
    inboxAs($reader['headers'])->getJson($this->base)->assertForbidden();
    formPost($reader['headers'], $this->base, ['items' => [], 'form_id' => (string) Str::uuid7(), 'version' => 'x'])->assertForbidden();
});

it('needs a key to save, and none to price', function (): void {
    inboxAs($this->headers)->postJson($this->base, [])->assertStatus(400)->assertJsonPath('code', 'idempotency-key-required');
    // its answers aren't kept for a replay: one key, two forms
    formPost($this->headers, "{$this->base}/quote", ['items' => []], 'same')->assertOk();
    formPost($this->headers, "{$this->base}/quote", ['items' => [], 'shipping' => 5], 'same')->assertOk()->assertJsonPath('data.shipping.fee', 5);
    inboxAs($this->headers)->postJson("{$this->base}/quote", ['items' => []])->assertOk()->assertJsonPath('data.problems', ['no-items', 'needs-fee']);
});

it('asks for a deposit that never got asked, when the form comes back', function (): void {
    $form = ['items' => [['title' => 'فستان', 'unit_price' => 90000, 'quantity' => 1]], 'shipping' => 0, 'payment' => 'deposit'];
    $id = (string) Str::uuid7();
    $first = sendForm($this->headers, $this->base, $form, ['form_id' => $id])->assertCreated()->json('data');
    // the server died between the order and its deposit
    inWs($this->ws, function () use ($first): void {
        DB::table('payments_deposits')->delete();
        DB::table('orders_orders')->where('id', $first['order']['id'])->update(['deposit_status' => null, 'deposit_due' => null]);
    });
    Sleep::fake();
    $soon = sendForm($this->headers, $this->base, $form, ['form_id' => $id])->assertCreated()->json('data');
    expect($soon['deposit'])->toBeNull()->and($soon['deposit_failed'])->toBeFalse(); // perhaps the first try is still at it
    $this->travel(3)->minutes();
    $again = sendForm($this->headers, $this->base, [...$form, 'payment' => 'cod'], ['form_id' => $id])->assertCreated()->json('data');
    expect($again['repeated'])->toBeTrue()->and($again['deposit']['amount']['amount'])->toBe(18000)->and($again['order']['deposit']['status'])->toBe('requested');
});

it('asks for it by itself when the server died and nobody sends the form again', function (): void {
    $jobs = [];
    Queue::fake([AskFormDeposit::class]);
    $form = ['items' => [['title' => 'فستان', 'unit_price' => 90000, 'quantity' => 1]], 'shipping' => 0, 'payment' => 'deposit', 'deposit' => 25000];
    $first = sendForm($this->headers, $this->base, $form)->assertCreated()->json('data');
    Queue::assertPushed(AskFormDeposit::class, function (AskFormDeposit $job) use (&$jobs): bool {
        $jobs[] = $job;

        return $job->amount === 25000 && $job->delay > 120;
    });
    $sent = count($this->fake->sent);
    $run = fn () => inWs($this->ws, fn () => $jobs[0]->handle(app(OrderForm::class)));
    $this->travel(3)->minutes();
    $run(); // it was asked for: nothing to do
    expect(inWs($this->ws, fn () => DB::table('payments_deposits')->count()))->toBe(1)->and(count($this->fake->sent))->toBe($sent);

    inWs($this->ws, function () use ($first): void {
        DB::table('payments_deposits')->delete();
        DB::table('orders_orders')->where('id', $first['order']['id'])->update(['deposit_status' => null, 'deposit_due' => null]);
    });
    $run();
    $run();
    expect(inWs($this->ws, fn () => DB::table('payments_deposits')->pluck('amount')->all()))->toBe([25000])->and(count($this->fake->sent))->toBe($sent + 1);
});

it('lets the customer\'s yes count for the last piece and for what was sold knowingly, not for what ran out since (#199)', function (string $source, bool $knowingly, string $status): void {
    config(['trik.features.order_checks' => 'all']);
    askConfirmations($this->headers);
    inboxAs($this->headers)->putJson('/v1/confirmation/settings', ['checks' => ['enabled' => true]])->assertOk();
    $id = $source === 'builtin' ? formProduct($this->headers, ['title' => 'طرحة', 'price' => 18000, 'stock' => $knowingly ? 0 : 1])['id'] : (string) Str::uuid7();
    if ($source === 'store') {
        inWs($this->ws, function () use ($id, $knowingly): void {
            $store = (string) Str::uuid7();
            DB::table('commerce_stores')->insert(['id' => $store, 'workspace_id' => $this->ws, 'platform' => 'custom', 'shop_domain' => 'shop-'.Str::random(8), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('commerce_products')->insert(['id' => $id, 'workspace_id' => $this->ws, 'store_id' => $store, 'source' => 'store', 'external_id' => '9', 'title' => 'طرحة', 'status' => 'active', 'price' => 18000, 'currency' => 'EGP',
                'stock' => $knowingly ? 0 : 1, 'variants' => '[]', 'source_updated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        });
    }
    $order = sendForm($this->headers, $this->base, ['items' => [['product_id' => $id, 'quantity' => 1]], 'shipping' => 0], ['sell_without_stock' => $knowingly])->assertCreated()->json('data.order.id');
    if ($source === 'store' && ! $knowingly) {
        inWs($this->ws, fn () => DB::table('commerce_products')->where('id', $id)->update(['stock' => 0])); // sold in the store meanwhile, which holds nothing for a chat
    }
    $run = inWs($this->ws, fn () => DB::table('confirmation_runs')->where('order_id', $order)->value('id'));
    tapButton($this->number, "trik:c1:confirm:{$run}");
    $after = inWs($this->ws, fn () => Order::query()->findOrFail($order));
    expect($after->status->value)->toBe($status)->and($after->needs_call_reason)->toBe($status === 'confirmed' ? null : 'out_of_stock');
})->with([
    'our last piece' => ['builtin', false, 'confirmed'],
    'ours, sold out, knowingly' => ['builtin', true, 'confirmed'],
    'the store\'s, sold out, knowingly' => ['store', true, 'confirmed'],
    'the store\'s, gone since' => ['store', false, 'confirming'],
]);

it('doesn\'t call the last piece sold out to the very form that took it', function (): void {
    $dress = formDress($this->headers);
    $line = ['product_id' => $dress['id'], 'variant_id' => $dress['variants'][1]['id'], 'quantity' => 1]; // the only one
    $form = ['items' => [$line], 'address' => maadi(), 'shipping' => 6000];
    $id = (string) Str::uuid7();
    $seen = formPost($this->headers, "{$this->base}/quote", [...$form, 'form_id' => $id])->assertOk()->json('data');
    $first = formPost($this->headers, $this->base, [...$form, 'form_id' => $id, 'version' => $seen['version']])->assertCreated()->json('data');
    expect(stockNow($this->ws, $dress['id'], $line['variant_id']))->toBe(0);

    // the answer was lost, and the form is priced again: the same as the agent saw, so it can be sent again as it was
    $again = formPost($this->headers, "{$this->base}/quote", [...$form, 'form_id' => strtoupper($id)])->assertOk()->json('data');
    expect($again['short'])->toBeFalse()->and($again['lines'][0]['stock'])->toBe(1)->and($again['version'])->toBe($seen['version']);
    formPost($this->headers, $this->base, [...$form, 'form_id' => $id, 'version' => $again['version']])->assertCreated()
        ->assertJsonPath('data.repeated', true)->assertJsonPath('data.order.id', $first['order']['id']);

    // sold out it is, for any other form
    formPost($this->headers, "{$this->base}/quote", [...$form, 'form_id' => (string) Str::uuid7()])->assertJsonPath('data.short', true)->assertJsonPath('data.lines.0.stock', 0);
    formPost($this->headers, "{$this->base}/quote", $form)->assertJsonPath('data.short', true);

    // cancelled, its piece went back: it counts once
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($first['order']['id'], OrderStatus::Cancelled, null, 'agent'));
    formPost($this->headers, "{$this->base}/quote", [...$form, 'form_id' => $id])->assertJsonPath('data.lines.0.stock', 1);
});
