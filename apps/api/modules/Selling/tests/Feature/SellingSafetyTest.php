<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Selling\Application\Jobs\NotifyBackInStock;
use Modules\Selling\Application\StockAlerts;
use Modules\Selling\Application\StockAlertsCarry;
use Modules\Selling\Domain\ShopperReply;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\Selling\Infrastructure\Models\StockAlert;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Application\WorkspaceLocale;

/* Money, merges, stale confirmations and the timing of alerts (review of WP23). */
beforeEach(function (): void {
    config(['trik.features.chat_commerce' => 'all', 'trik.features.interactive_messages' => 'all', 'trik.features.crm' => 'all', 'campaigns.quiet_hours' => 'off']);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->fake = app(FakeWhatsApp::class);
    $s = inboxWithConversation('Safety Store');
    $this->ws = $s['workspace'];
    $this->headers = $s['headers'];
    $this->conversation = $s['conversation'];
    $this->number = $s['number'];
    $this->base = "/v1/inbox/conversations/{$this->conversation}/cart";
});

function safePost(array $headers, string $path, array $body = []): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'x-'.Str::random(12)])->postJson($path, $body);
}

function safeProduct(array $headers, array $body): string
{
    return (string) safePost($headers, '/v1/catalog/products', $body)->assertCreated()->json('data.id');
}

it('sells in the workspace\'s currency and refuses a cart priced in another one', function (): void {
    inWs($this->ws, fn () => app(WorkspaceLocale::class)->update($this->ws, ['currency' => 'SAR'], null));

    $dates = safePost($this->headers, '/v1/catalog/products', ['title' => 'تمر', 'price' => 4500])->assertCreated()->assertJsonPath('data.currency', 'SAR')->json('data.id');
    safePost($this->headers, '/v1/catalog/products', ['title' => 'x', 'price' => 1, 'currency' => 'XYZ'])->assertStatus(422);
    safePost($this->headers, "{$this->base}/items", ['product_id' => $dates, 'quantity' => 2])->assertOk()->assertJsonPath('data.currency', 'SAR');
    inboxAs($this->headers)->patchJson($this->base, ['address' => ['raw' => 'Riyadh, Olaya St 12']])->assertOk()->assertJsonPath('data.ready', true);

    $order = safePost($this->headers, "{$this->base}/checkout")->assertCreated()->json('data.order');
    expect(inWs($this->ws, fn () => Order::query()->findOrFail($order['id'])->currency))->toBe('SAR');

    // a product in Egyptian pounds can't be checked out by a Saudi workspace (fees and coupons are in riyals)
    $egp = safeProduct($this->headers, ['title' => 'Mug', 'price' => 10000, 'currency' => 'EGP']);
    $cart = safePost($this->headers, "{$this->base}/items", ['product_id' => $egp])->assertOk()->json('data');
    expect($cart['problems'])->toContain('currency-mismatch')->and($cart['ready'])->toBeFalse();
    safePost($this->headers, "{$this->base}/checkout")->assertStatus(409)->assertJsonPath('code', 'cart-not-ready');
});

it('never takes a price, discount or fee from the request', function (): void {
    $p = safeProduct($this->headers, ['title' => 'Pen', 'price' => 1000]);
    foreach ([['price' => 1], ['unit_price' => 1], ['total' => 1]] as $forged) {
        safePost($this->headers, "{$this->base}/items", ['product_id' => $p, ...$forged])->assertStatus(422);
    }
    foreach ([['discount' => 1000], ['shipping' => 0], ['total' => 1], ['items' => []], ['contact_id' => (string) Str::uuid7()]] as $forged) {
        inboxAs($this->headers)->patchJson($this->base, $forged)->assertStatus(422);
    }
    safePost($this->headers, "{$this->base}/items", ['product_id' => $p])->assertOk()->assertJsonPath('data.total', 1000);
    safePost($this->headers, "{$this->base}/checkout", ['total' => 1])->assertStatus(422);
});

it('checks out only the cart the customer was shown', function (): void {
    $cap = safeProduct($this->headers, ['title' => 'Cap', 'price' => 8000]);
    $scarf = safeProduct($this->headers, ['title' => 'Scarf', 'price' => 12000]);
    tapButton($this->number, ShopperReply::add($cap));
    $shown = end($this->fake->sent)['message'];
    expect($shown)->toBeInstanceOf(ButtonsMessage::class);
    $confirm = (string) array_key_first($shown->buttons);
    inboxAs($this->headers)->patchJson($this->base, ['address' => ['raw' => '5 عباس العقاد مدينة نصر', 'governorate' => 'C']])->assertOk();

    // the agent adds a scarf after the customer saw the cart: their old button places nothing and they get the new cart
    safePost($this->headers, "{$this->base}/items", ['product_id' => $scarf])->assertOk();
    $n = count($this->fake->sent);
    tapButton($this->number, $confirm);
    expect(inWs($this->ws, fn () => Order::query()->count()))->toBe(0);
    $fresh = $this->fake->sent[$n]['message'];
    expect($fresh)->toBeInstanceOf(ButtonsMessage::class)->and($fresh->body)->toContain('200');
    $again = (string) array_key_first($fresh->buttons);
    expect($again)->not->toBe($confirm);

    // a price change is a change too
    inboxAs($this->headers)->patchJson("/v1/catalog/products/{$scarf}", ['price' => 15000])->assertOk();
    tapButton($this->number, $again);
    expect(inWs($this->ws, fn () => Order::query()->count()))->toBe(0);

    tapButton($this->number, (string) array_key_first(end($this->fake->sent)['message']->buttons));
    expect(inWs($this->ws, fn () => Order::query()->sole()->total))->toBe(23000);
    // a button without the version is not ours
    expect(ShopperReply::parse('trik:s1:checkout:'.inWs($this->ws, fn () => Cart::query()->sole()->id)))->toBeNull();
});

it('moves carts and stock alerts with a customer merge, and back with the undo', function (): void {
    $p = safeProduct($this->headers, ['title' => 'Lamp', 'price' => 50000, 'stock' => 5]);
    $gone = safeProduct($this->headers, ['title' => 'Vase', 'price' => 30000, 'stock' => 0]);
    // the same customer writes from a second phone: a second contact with its own conversation
    deliver($this->number, customerWrites(from: '201155556666', text: 'second phone', id: 'wamid.'.Str::random(10), pnid: $this->number->external_id));
    [$target, $source, $sourceConversation] = inWs($this->ws, fn () => [
        (string) DB::table('contacts_contacts')->where('phone', '201012345678')->value('id'),
        (string) DB::table('contacts_contacts')->where('phone', '201155556666')->value('id'),
        (string) DB::table('inbox_conversations')->join('contacts_contacts', 'contacts_contacts.id', '=', 'inbox_conversations.contact_id')->where('contacts_contacts.phone', '201155556666')->value('inbox_conversations.id'),
    ]);
    $src = "/v1/inbox/conversations/{$sourceConversation}";

    // the source checked out one cart (its stock comes back if that order is cancelled) and has another open
    safePost($this->headers, "{$src}/cart/items", ['product_id' => $p])->assertOk();
    inboxAs($this->headers)->patchJson("{$src}/cart", ['address' => ['raw' => 'Dokki, Giza']])->assertOk();
    $order = safePost($this->headers, "{$src}/cart/checkout")->assertCreated()->json('data.order.id');
    safePost($this->headers, "{$src}/cart/items", ['product_id' => $p])->assertOk();
    // the target has an open cart too; both wait for the vase
    safePost($this->headers, "{$this->base}/items", ['product_id' => $p, 'quantity' => 2])->assertOk();
    safePost($this->headers, "{$src}/stock-alerts", ['product_id' => $gone, 'customer_asked' => true])->assertCreated();
    safePost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $gone, 'customer_asked' => true])->assertCreated();

    $merge = inboxAs([...$this->headers, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/v1/contacts/{$target}/merge", ['source_id' => $source])->assertCreated()->json('data');

    $carts = inWs($this->ws, fn () => Cart::query()->orderBy('created_at')->get());
    expect($carts)->toHaveCount(3)
        ->and($carts->pluck('contact_id')->unique()->values()->all())->toBe([$target])
        ->and($carts->pluck('conversation_id')->unique()->values()->all())->toBe([$this->conversation])
        ->and($carts->firstWhere('order_id', $order)?->status)->toBe('checked_out')
        // one open cart per conversation: the target's
        ->and($carts->where('status', 'open')->sole()->items[0]['quantity'])->toBe(2);
    $alerts = inWs($this->ws, fn () => StockAlert::query()->get());
    expect($alerts->pluck('contact_id')->unique()->values()->all())->toBe([$target])
        ->and($alerts->where('status', 'waiting'))->toHaveCount(1);

    // the order checked out before the merge, cancelled after it, still gives its stock back
    inboxAs($this->headers)->getJson("/v1/catalog/products/{$p}")->assertJsonPath('data.stock', 4);
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order, OrderStatus::Cancelled, null, 'agent', 'changed mind', CancelReason::CustomerCancelled));
    inboxAs($this->headers)->getJson("/v1/catalog/products/{$p}")->assertJsonPath('data.stock', 5);

    inboxAs($this->headers)->postJson("/v1/crm/merges/{$merge['id']}/undo")->assertNoContent();
    $back = inWs($this->ws, fn () => Cart::query()->where('contact_id', $source)->get());
    expect($back)->toHaveCount(2)->and($back->pluck('conversation_id')->unique()->values()->all())->toBe([$sourceConversation])
        ->and($back->where('status', 'open'))->toHaveCount(1)
        ->and(inWs($this->ws, fn () => StockAlert::query()->where('status', 'waiting')->count()))->toBe(2);
});

it('keeps back-in-stock alerts for after quiet hours and lets in-stock ones pass still-waiting ones', function (): void {
    // quiet hours around the workspace's time now (Cairo), then outside them
    $cairo = CarbonImmutable::now('Africa/Cairo');
    config(['campaigns.quiet_hours' => $cairo->subHour()->format('H:i').'-'.$cairo->addHour()->format('H:i')]);
    $lamp = safeProduct($this->headers, ['title' => 'Lamp', 'price' => 50000, 'stock' => 0]);
    safePost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $lamp, 'customer_asked' => true])->assertCreated();
    safePost($this->headers, "/v1/catalog/products/{$lamp}/stock", ['set' => 3])->assertOk();

    $n = count($this->fake->sent);
    expect(inWs($this->ws, fn () => app(StockAlerts::class)->notifyDue(10)['notified']))->toBe(0)->and(count($this->fake->sent))->toBe($n)
        ->and(inWs($this->ws, fn () => StockAlert::query()->sole()->status))->toBe('waiting');
    config(['campaigns.quiet_hours' => $cairo->addHours(2)->format('H:i').'-'.$cairo->addHours(4)->format('H:i')]);
    expect(inWs($this->ws, fn () => app(StockAlerts::class)->notifyDue(10)['notified']))->toBe(1);

    // an older alert on a variant still out of stock doesn't hold back a newer one that can go
    config(['campaigns.quiet_hours' => 'off']);
    $tee = safePost($this->headers, '/v1/catalog/products', ['title' => 'Tee', 'price' => 1000, 'variants' => [['title' => 'M', 'stock' => 0], ['title' => 'L', 'stock' => 1]]])->json('data');
    $mug = safeProduct($this->headers, ['title' => 'Mug', 'price' => 1000, 'stock' => 0]);
    safePost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $tee['id'], 'variant_id' => $tee['variants'][0]['id'], 'customer_asked' => true])->assertCreated();
    $this->travel(1)->minutes();
    safePost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $mug, 'customer_asked' => true])->assertCreated();
    safePost($this->headers, "/v1/catalog/products/{$mug}/stock", ['set' => 1])->assertOk();
    $this->travel(1)->minutes();
    expect(inWs($this->ws, fn () => app(StockAlerts::class)->notifyDue(1)['notified']))->toBe(0)
        ->and(inWs($this->ws, fn () => app(StockAlerts::class)->notifyDue(1)['notified']))->toBe(1);
});

it('continues a workspace whose back-in-stock run stopped at the cap on the next five-minute run (review follow-up)', function (): void {
    config(['selling.stock_alerts_per_run' => 1]);
    StockAlertsCarry::take();
    foreach (['Lamp', 'Mug'] as $title) {
        $p = safeProduct($this->headers, ['title' => $title, 'price' => 1000, 'stock' => 0]);
        safePost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $p, 'customer_asked' => true])->assertCreated();
        safePost($this->headers, "/v1/catalog/products/{$p}/stock", ['set' => 2])->assertOk();
    }

    $n = count($this->fake->sent);
    inWs($this->ws, function (): void {
        NotifyBackInStock::dispatch($this->ws);
    });
    expect(count($this->fake->sent))->toBe($n + 1)
        ->and(inWs($this->ws, fn () => StockAlert::query()->where('status', 'waiting')->count()))->toBe(1);

    // the next run queues it again, though no product changed since
    Queue::fake([NotifyBackInStock::class]);
    $this->artisan('selling:stock-alerts')->assertSuccessful();
    Queue::assertPushed(NotifyBackInStock::class, fn (NotifyBackInStock $job): bool => $job->workspaceId === $this->ws);
    expect(StockAlertsCarry::take())->toBe([]);

    // a run below the cap carries nothing
    config(['selling.stock_alerts_per_run' => 10]);
    expect(inWs($this->ws, fn () => app(StockAlerts::class)->notifyDue(10)))->toMatchArray(['notified' => 1, 'capped' => false]);
});
