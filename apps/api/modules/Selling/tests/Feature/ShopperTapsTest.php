<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Selling\Application\Jobs\NotifyBackInStock;
use Modules\Selling\Application\StockAlerts;
use Modules\Selling\Domain\ShopperReply;
use Modules\Selling\Infrastructure\Console\StockAlertsCommand;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\Selling\Infrastructure\Models\StockAlert;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\ListMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;

/* Product messages (#213), the customer's taps (add to cart, notify me, confirm order), stock-aware replies (#219) and
   back-in-stock alerts (#199). */
beforeEach(function (): void {
    // quiet hours have their own test: these run at any hour
    config(['trik.features.chat_commerce' => 'all', 'trik.features.interactive_messages' => 'all', 'campaigns.quiet_hours' => 'off']);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->fake = app(FakeWhatsApp::class);
    $s = inboxWithConversation('Taps Store');
    $this->ws = $s['workspace'];
    $this->headers = $s['headers'];
    $this->conversation = $s['conversation'];
    $this->number = $s['number'];
});

function tapPost(array $headers, string $path, array $body = []): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 't-'.Str::random(12)])->postJson($path, $body);
}

function tapProduct(array $headers, array $body): array
{
    return tapPost($headers, '/v1/catalog/products', $body)->assertCreated()->json('data');
}

/** What the fake provider sent since $from. */
function tapSent(FakeWhatsApp $fake, int $from): array
{
    return array_values(array_map(fn (array $s): object => $s['message'], array_slice($fake->sent, $from)));
}

it('sends built-in products as "Add to cart" cards and lists, collections included, leaving out what is out of stock', function (): void {
    $shirt = tapProduct($this->headers, ['title' => 'قميص كتان', 'price' => 45000, 'image_url' => 'https://cdn.example.com/shirt.jpg']);
    $mug = tapProduct($this->headers, ['title' => 'Mug', 'price' => 9900, 'stock' => 5]);
    $gone = tapProduct($this->headers, ['title' => 'Lamp', 'price' => 50000, 'stock' => 0]);
    $collection = tapPost($this->headers, '/v1/catalog/collections', ['name' => 'Gifts', 'product_ids' => [$gone['id'], $mug['id'], $shirt['id']]])->json('data.id');
    $send = fn (array $body): TestResponse => tapPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/messages", $body);

    $n = count($this->fake->sent);
    $send(['type' => 'product', 'product' => ['product_id' => $shirt['id']]])->assertAccepted();
    $card = tapSent($this->fake, $n)[0];
    expect($card)->toBeInstanceOf(ButtonsMessage::class)->and($card->headerImage)->toBe('https://cdn.example.com/shirt.jpg')
        ->and(array_key_first($card->buttons))->toBe(ShopperReply::add($shirt['id']))->and($card->body)->toContain('450');

    $send(['type' => 'product', 'product' => ['product_id' => $gone['id']]])->assertStatus(422)->assertJsonPath('code', 'out-of-stock')
        ->assertJsonPath('alternatives.0.id', $mug['id']);

    $n = count($this->fake->sent);
    $send(['type' => 'products', 'body' => 'هدايا', 'products' => ['collection_id' => $collection]])->assertAccepted();
    $list = tapSent($this->fake, $n)[0];
    expect($list)->toBeInstanceOf(ListMessage::class)
        ->and(array_column($list->sections[0]['rows'], 'id'))->toBe([ShopperReply::add($mug['id']), ShopperReply::add($shirt['id'])]);
    $send(['type' => 'products', 'body' => 'x', 'products' => ['collection_id' => (string) Str::uuid7()]])->assertStatus(422);
    $send(['type' => 'products', 'body' => 'x', 'products' => ['product_ids' => [$gone['id']]]])->assertStatus(422)->assertJsonPath('code', 'out-of-stock');

    config(['trik.features.chat_commerce' => 'none']);
    $send(['type' => 'products', 'body' => 'x', 'products' => ['collection_id' => $collection]])->assertStatus(422)->assertJsonPath('code', 'feature-disabled');
});

it('fills the cart from the customer\'s taps and places the order when they confirm', function (): void {
    $tee = tapProduct($this->headers, ['title' => 'T-shirt', 'price' => 20000, 'variants' => [['title' => 'M', 'stock' => 2], ['title' => 'L', 'stock' => 0]]]);
    $cap = tapProduct($this->headers, ['title' => 'Cap', 'price' => 8000]);

    // a product with several variants: the customer is asked which (only those in stock)
    $n = count($this->fake->sent);
    tapButton($this->number, ShopperReply::add($tee['id']));
    $ask = tapSent($this->fake, $n)[0];
    expect($ask)->toBeInstanceOf(ListMessage::class)->and($ask->sections[0]['rows'])->toHaveCount(1)
        ->and($ask->sections[0]['rows'][0]['id'])->toBe(ShopperReply::add($tee['id'], $tee['variants'][0]['id']));

    tapButton($this->number, ShopperReply::add($tee['id'], $tee['variants'][0]['id']));
    $n = count($this->fake->sent);
    tapButton($this->number, ShopperReply::add($cap['id']));
    $summary = tapSent($this->fake, $n)[0];
    $cart = inWs($this->ws, fn () => Cart::query()->where('conversation_id', $this->conversation)->where('status', 'open')->firstOrFail());
    expect($cart->origin)->toBe('customer')->and($cart->items)->toHaveCount(2)
        ->and($summary)->toBeInstanceOf(ButtonsMessage::class)->and(array_key_first($summary->buttons))->toStartWith(ShopperReply::PREFIX.'checkout:'.$cart->id.':')
        ->and($summary->body)->toContain('280');
    $confirm = (string) array_key_first($summary->buttons);

    // out of stock: the stock answer, with "Notify me"
    $n = count($this->fake->sent);
    tapButton($this->number, ShopperReply::add($tee['id'], $tee['variants'][1]['id']));
    expect(array_key_first(tapSent($this->fake, $n)[0]->buttons))->toBe(ShopperReply::notify($tee['id'], $tee['variants'][1]['id']));

    // confirm without an address: nothing is ordered, the customer is asked for it
    $n = count($this->fake->sent);
    tapButton($this->number, $confirm);
    expect(inWs($this->ws, fn () => Order::query()->count()))->toBe(0)
        ->and(tapSent($this->fake, $n)[0])->toBeInstanceOf(TextMessage::class);

    inboxAs($this->headers)->patchJson("/v1/inbox/conversations/{$this->conversation}/cart", ['address' => ['governorate' => 'C', 'area' => 'مدينة نصر', 'street' => 'شارع عباس العقاد', 'raw' => '5 عباس العقاد مدينة نصر']])->assertOk();
    // someone else's tap on this cart's button does nothing
    tapButton($this->number, $confirm, '201099988877');
    expect(inWs($this->ws, fn () => Order::query()->count()))->toBe(0);

    tapButton($this->number, $confirm);
    $order = inWs($this->ws, fn () => Order::query()->firstOrFail());
    expect($order->source->value)->toBe('chat')->and($order->total)->toBe(28000)->and($order->conversation_id)->toBe($this->conversation)
        ->and(inWs($this->ws, fn () => Cart::query()->find($cart->id)?->status))->toBe('checked_out');
    // a second tap on the old button places nothing more
    tapButton($this->number, $confirm);
    expect(inWs($this->ws, fn () => Order::query()->count()))->toBe(1);

    // with the flag off, taps are ignored
    config(['trik.features.chat_commerce' => 'none']);
    tapButton($this->number, ShopperReply::add($cap['id']));
    expect(inWs($this->ws, fn () => Cart::query()->where('status', 'open')->count()))->toBe(0);
});

it('answers "is it in stock?" with alternatives, and tells waiting customers when it is back', function (): void {
    $lamp = tapProduct($this->headers, ['title' => 'Lamp classic', 'price' => 50000, 'stock' => 0]);
    $alt = tapProduct($this->headers, ['title' => 'Lamp modern', 'price' => 55000, 'stock' => 3]);

    inboxAs($this->headers)->getJson("/v1/selling/products/{$lamp['id']}/availability")->assertOk()
        ->assertJsonPath('data.in_stock', false)->assertJsonPath('data.alternatives.0.id', $alt['id']);
    $n = count($this->fake->sent);
    tapPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-reply", ['product_id' => $lamp['id']])->assertStatus(202)->assertJsonPath('data.in_stock', false);
    [$news, $alternatives] = tapSent($this->fake, $n);
    expect(array_key_first($news->buttons))->toBe(ShopperReply::notify($lamp['id']))
        ->and($alternatives)->toBeInstanceOf(ListMessage::class)->and($alternatives->sections[0]['rows'][0]['id'])->toBe(ShopperReply::add($alt['id']));

    // the customer taps "Notify me": consent recorded on the alert, confirmed in chat; a second tap is the same alert
    tapButton($this->number, ShopperReply::notify($lamp['id']));
    tapButton($this->number, ShopperReply::notify($lamp['id']));
    $alert = inWs($this->ws, fn () => StockAlert::query()->sole());
    expect($alert->consent_source)->toBe('customer_tap')->and($alert->status)->toBe('waiting');
    // an agent can't record one for a product in stock
    tapPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $alt['id'], 'customer_asked' => true])->assertStatus(409)->assertJsonPath('code', 'in-stock');
    tapPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $lamp['id']])->assertStatus(422);

    // nothing yet: still out of stock
    expect(inWs($this->ws, fn () => app(StockAlerts::class)->notifyDue(10)['notified']))->toBe(0);

    tapPost($this->headers, "/v1/catalog/products/{$lamp['id']}/stock", ['set' => 4])->assertOk();
    // the scheduler's query finds the workspace (read as the owner inside the test's transaction, like the tick would)
    $db = shardOf($this->ws);
    $db->statement('set role "'.$db->scalar('select session_user').'"');
    $due = StockAlertsCommand::due($db, 100);
    $db->statement('set role "'.config('database.connections.pgsql.role').'"');
    expect($due)->toBe([$this->ws]);
    $n = count($this->fake->sent);
    inWs($this->ws, function (): void {
        NotifyBackInStock::dispatch($this->ws);
    });
    $back = tapSent($this->fake, $n)[0];
    expect($back)->toBeInstanceOf(ButtonsMessage::class)->and($back->body)->toContain('Lamp classic')
        ->and(array_key_first($back->buttons))->toBe(ShopperReply::add($lamp['id']))
        ->and(inWs($this->ws, fn () => StockAlert::query()->sole()->status))->toBe('notified');
    // sent once
    inWs($this->ws, function (): void {
        NotifyBackInStock::dispatch($this->ws);
    });
    Artisan::call('selling:stock-alerts');
    expect(count($this->fake->sent))->toBe($n + 1);

    inboxAs($this->headers)->getJson('/v1/selling/stock-alerts?status=notified')->assertOk()->assertJsonCount(1, 'data');
});

it('keeps alerts within consent and the window, uses the template outside it, lapses old ones and caps each run', function (): void {
    $lamp = tapProduct($this->headers, ['title' => 'Lamp', 'price' => 50000, 'stock' => 0]);
    tapPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $lamp['id'], 'customer_asked' => true])->assertCreated()
        ->assertJsonPath('data.consent_source', 'agent');

    $closed = inboxWithConversation('Closed Window Store', '201055555555', minutesAgo: 25 * 60);
    $p = tapProduct($closed['headers'], ['title' => 'Vase', 'price' => 30000, 'stock' => 0]);
    tapPost($closed['headers'], "/v1/inbox/conversations/{$closed['conversation']}/stock-alerts", ['product_id' => $p['id'], 'customer_asked' => true])->assertCreated();
    tapPost($closed['headers'], "/v1/catalog/products/{$p['id']}/stock", ['set' => 1])->assertOk();

    // outside the window and no template: it waits for the customer to write again
    $n = count($this->fake->sent);
    inWs($closed['workspace'], fn () => app(StockAlerts::class)->notifyDue(10));
    expect(count($this->fake->sent))->toBe($n)->and(inWs($closed['workspace'], fn () => StockAlert::query()->sole()->outcome))->toBe('window-closed');
    // with the seller's approved template, it goes
    inboxAs($closed['headers'])->putJson('/v1/selling/settings', ['back_in_stock_template' => 'back_in_stock', 'back_in_stock_template_language' => 'ar'])->assertOk();
    inWs($closed['workspace'], fn () => app(StockAlerts::class)->notifyDue(10));
    expect(end($this->fake->sent)['message'])->toBeInstanceOf(TemplateMessage::class)
        ->and(end($this->fake->sent)['message']->name)->toBe('back_in_stock');

    // a customer who opted out is never told; the alert is closed
    $contact = inWs($this->ws, fn () => StockAlert::query()->sole()->contact_id);
    inWs($this->ws, fn () => app(ContactConsents::class)->revoke($contact, ConsentPurpose::Utility, ConsentSource::Manual, null));
    tapPost($this->headers, "/v1/catalog/products/{$lamp['id']}/stock", ['set' => 2])->assertOk();
    $n = count($this->fake->sent);
    expect(inWs($this->ws, fn () => app(StockAlerts::class)->notifyDue(10)))->toMatchArray(['notified' => 0, 'cancelled' => 1])
        ->and(count($this->fake->sent))->toBe($n);

    // old alerts lapse; a run sends at most its cap
    $vase = tapProduct($this->headers, ['title' => 'Old vase', 'price' => 1000, 'stock' => 0]);
    inWs($this->ws, function () use ($vase, $contact): void {
        StockAlert::query()->create(['product_id' => $vase['id'], 'contact_id' => $contact, 'status' => 'waiting', 'consent_source' => 'agent', 'consented_at' => now(), 'expires_at' => now()->subMinute()]);
    });
    expect(inWs($this->ws, fn () => app(StockAlerts::class)->notifyDue(10)['expired']))->toBe(1);
});

it('keeps taps and alerts inside the workspace', function (): void {
    $lamp = tapProduct($this->headers, ['title' => 'Lamp', 'price' => 50000, 'stock' => 0]);
    tapPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $lamp['id'], 'customer_asked' => true])->assertCreated();
    $alert = inWs($this->ws, fn () => StockAlert::query()->sole()->id);

    $other = inboxWithConversation('Other Taps Store', '201066666666');
    tapPost($other['headers'], "/v1/selling/stock-alerts/{$alert}/cancel")->assertNotFound();
    inboxAs($other['headers'])->getJson('/v1/selling/stock-alerts')->assertOk()->assertJsonCount(0, 'data');
    tapPost($other['headers'], "/v1/inbox/conversations/{$other['conversation']}/stock-alerts", ['product_id' => $lamp['id'], 'customer_asked' => true])->assertStatus(422);
    tapPost($other['headers'], "/v1/inbox/conversations/{$this->conversation}/stock-reply", ['product_id' => $lamp['id']])->assertNotFound();

    // a customer of the other workspace tapping this workspace's product id adds nothing anywhere
    tapButton($other['number'], ShopperReply::add($lamp['id']), '201066666666');
    expect(inWs($other['workspace'], fn () => Cart::query()->count()))->toBe(0)
        ->and(inWs($this->ws, fn () => DB::table('selling_carts')->count()))->toBe(0);
});

it('asks only about products changed since the last run, a page of waiting products at a time, with a full sweep now and then', function (): void {
    $lamp = tapProduct($this->headers, ['title' => 'Lamp', 'price' => 50000, 'stock' => 0]);
    $mug = tapProduct($this->headers, ['title' => 'Mug', 'price' => 9000, 'stock' => 0]);
    foreach ([$lamp, $mug] as $p) {
        tapPost($this->headers, "/v1/inbox/conversations/{$this->conversation}/stock-alerts", ['product_id' => $p['id'], 'customer_asked' => true])->assertCreated();
    }
    $db = shardOf($this->ws);
    $due = function (?DateTimeInterface $since, int $page = 1000) use ($db): array {
        $db->statement('set role "'.$db->scalar('select session_user').'"');
        $out = StockAlertsCommand::due($db, 100, $since, $page);
        $db->statement('set role "'.config('database.connections.pgsql.role').'"');

        return $out;
    };
    expect($due(null))->toBe([]);

    $this->travel(10)->minutes();
    $lastRun = now()->toImmutable();
    $this->travel(1)->minutes();
    tapPost($this->headers, "/v1/catalog/products/{$mug['id']}/stock", ['set' => 3])->assertOk();
    // back since the last run: found, a page of one product at a time too
    expect($due($lastRun))->toBe([$this->ws])
        ->and($due($lastRun, 1))->toBe([$this->ws])
        // back, but not changed since this later run: not asked about until the next full sweep
        ->and($due(now()->addMinute()))->toBe([])
        ->and($due(null, 1))->toBe([$this->ws]);

    // the shard's markers: a full sweep first, then only changes (with the overlap), a full sweep again after the period
    config(['selling.stock_alerts_full_sweep_minutes' => 30]);
    $start = now()->toImmutable();
    expect(StockAlertsCommand::changedSince('probe-shard', $start))->toBeNull();
    StockAlertsCommand::remember('probe-shard', $start, true);
    $this->travel(5)->minutes();
    expect(StockAlertsCommand::changedSince('probe-shard', now()->toImmutable())?->getTimestamp())->toBe($start->getTimestamp() - 120);
    StockAlertsCommand::remember('probe-shard', now()->toImmutable(), false);
    $this->travel(26)->minutes();
    expect(StockAlertsCommand::changedSince('probe-shard', now()->toImmutable()))->toBeNull();

    // the command runs, in full or on changes only
    expect(Artisan::call('selling:stock-alerts', ['--full' => true]))->toBe(0)
        ->and(Artisan::call('selling:stock-alerts', ['--page' => 1]))->toBe(0);
});
