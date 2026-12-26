<?php

declare(strict_types=1);

use App\Support\Commerce\OrderStock;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Confirmation\Application\ConfirmOrder;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Payments\Application\Deposits;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Infrastructure\Models\Message;

/* Nobody confirms what isn't there (#199): the stock is asked when the customer says yes. */

beforeEach(function (): void {
    config(['trik.features.order_checks' => 'all', 'trik.features.call_queue' => 'all', 'trik.features.deposits' => 'all', 'trik.features.risk_actions' => 'all', 'trik.features.risk' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->s = confirmationWorkspace('Stock Store');
    $this->ws = $this->s['ws'];
    $this->store = (string) Str::uuid7();
    inWs($this->ws, fn () => DB::table('commerce_stores')->insert(['id' => $this->store, 'workspace_id' => $this->ws, 'platform' => 'shopify', 'shop_domain' => 'stock.myshopify.com', 'status' => 'active', 'scopes' => 'read_orders', 'installed_at' => now()]));
});

/** What the store says of the dress (powerupOrder's DRESS-1), as its webhook left it. */
function stockSays(?int $stock, ?DateTimeInterface $at = null, array $row = []): void
{
    inWs(test()->ws, fn () => DB::table('commerce_products')->upsert([[
        'id' => (string) Str::uuid7(), 'workspace_id' => test()->ws, 'store_id' => test()->store, 'external_id' => '700', 'title' => 'فستان', 'status' => 'active', 'currency' => 'EGP',
        'variants' => json_encode([['external_id' => '701', 'title' => 'M', 'sku' => 'DRESS-1', 'price' => 90000, 'stock' => $stock, 'tracked' => true]]),
        'source_updated_at' => $at ?? now()->addMinute(), 'updated_at' => $at ?? now(), ...$row,
    ]], ['store_id', 'external_id'], ['variants', 'source_updated_at', 'updated_at']));
}

/** The dress, ordered in the connected store. */
function orderFromStore(string $id = 'S-1'): Order
{
    return inWs(test()->ws, function () use ($id): Order {
        $order = app(RecordOrder::class)->handle(powerupOrder($id));
        DB::table('commerce_order_versions')->insert(['workspace_id' => test()->ws, 'store_id' => test()->store, 'external_id' => $id, 'source_updated_at' => now()]);

        return $order;
    });
}

function yes(Order $order): Order
{
    $run = inWs(test()->ws, fn () => ConfirmationRun::query()->where('order_id', $order->id)->sole());
    tapButton(test()->s['number'], "trik:c1:confirm:{$run->id}");

    return inWs(test()->ws, fn () => $order->refresh());
}

/** @return list<string> the texts the customer got, oldest first */
function textsToCustomer(): array
{
    return inWs(test()->ws, fn (): array => Message::query()->where('direction', 'out')->where('type', '<>', 'template')->orderBy('id')->get()->map(fn (Message $m): string => (string) json_encode($m->body, JSON_UNESCAPED_UNICODE))->all());
}

function events(Order $order, string $type): int
{
    return inWs(test()->ws, fn (): int => DB::table('orders_events')->where('order_id', $order->id)->where('type', $type)->count());
}

it('sends an order the store oversold to a person instead of confirming it, and tells the customer the truth, once', function (): void {
    $order = orderFromStore();
    stockSays(-1);
    expect(yes($order))->status->value->toBe('confirming')->needs_call_reason->toBe('out_of_stock');
    expect(inWs($this->ws, fn () => Call::query()->sole()->reason))->toBe('out_of_stock')
        ->and(textsToCustomer())->toHaveCount(1)->and(textsToCustomer()[0])->toContain('#S-1')->toContain('فستان')->toContain('بنراجع');

    yes($order); // they tap again: still theirs to decide, and nothing is said twice
    expect(textsToCustomer())->toHaveCount(1)->and(events($order, 'stock_short'))->toBe(1)->and(events($order, 'confirmation_escalated'))->toBe(1);

    stockSays(3);
    expect(yes($order)->status->value)->toBe('confirmed');
});

it('stops only as many orders as the store sold too many: the last ones, whoever answers first', function (): void {
    [$first, $second, $third] = [orderFromStore('S-1'), orderFromStore('S-2'), orderFromStore('S-3')];
    $of = fn (Order $o, int $minutes) => inWs($this->ws, fn () => $o->forceFill(['placed_at' => now()->subMinutes($minutes)])->save());
    [$of($first, 30), $of($second, 20), $of($third, 10)];
    stockSays(-1);
    expect(yes($third))->needs_call_reason->toBe('out_of_stock')
        ->and(yes($first)->status->value)->toBe('confirmed')->and(yes($second)->status->value)->toBe('confirmed');

    // the team gave the last piece to the third order all the same: the next one without is the one before it
    $fourth = orderFromStore('S-4');
    [$of($fourth, 15), stockSays(-2)];
    inboxAs($this->s['owner']['headers'])->postJson("/v1/orders/{$third->id}/confirm")->assertOk();
    expect(yes($fourth)->needs_call_reason)->toBe('out_of_stock');
});

it('never stops a yes for a number that does not say so', function (?int $stock, ?int $minutesFromOrder): void {
    $order = orderFromStore();
    if ($minutesFromOrder !== null) {
        stockSays($stock, now()->addMinutes($minutesFromOrder));
    }
    expect(yes($order)->status->value)->toBe('confirmed')->and(events($order, 'stock_short'))->toBe(0);
})->with([
    'the last piece is this order\'s' => [0, 1],
    'a number from before the order' => [-4, -5],
    'stock not tracked' => [null, 1],
    'no product known' => [null, null],
]);

it('does not believe a number Shopify may not count: one from before Trik asked, or from when it was still tracked', function (): void {
    $order = orderFromStore();
    stockSays(-3, null, ['variants' => json_encode([['external_id' => '701', 'title' => 'M', 'sku' => 'DRESS-1', 'price' => 90000, 'stock' => -3]])]);
    expect(yes($order)->status->value)->toBe('confirmed');
});

it('does nothing where the check is off', function (string $off): void {
    if ($off === 'the feature') {
        config(['trik.features.order_checks' => 'none']);
    } else {
        inboxAs($this->s['owner']['headers'])->putJson('/v1/confirmation/settings', ['checks' => ['stock' => false]])->assertOk();
    }
    $order = orderFromStore();
    stockSays(-1);
    expect(yes($order)->status->value)->toBe('confirmed');
})->with(['the feature', 'the seller\'s switch']);

it('asks for no deposit on what is not there, and does not confirm it once one is paid', function (): void {
    inboxAs($this->s['owner']['headers'])->putJson('/v1/confirmation/settings', ['risk_actions' => ['deposit_at' => 1]])->assertOk();
    $order = orderFromStore();
    stockSays(-1);
    expect(yes($order))->deposit_status->toBeNull()->needs_call_reason->toBe('out_of_stock');

    $second = orderFromStore('S-2');
    stockSays(5);
    expect(yes($second)->status->value)->toBe('awaiting_deposit');
    stockSays(-1);
    $deposit = inWs($this->ws, fn () => app(Deposits::class)->latest($second->id));
    inWs($this->ws, fn () => app(ManageOrder::class)->depositPaid($second->id, $deposit['amount']['amount'] ?? 1000, null));
    expect(inWs($this->ws, fn () => app(ConfirmOrder::class)->afterDeposit($second->id, null, 'whatsapp')))->toBeFalse()
        ->and(inWs($this->ws, fn () => $second->refresh()))->status->value->toBe('awaiting_deposit')->needs_call_reason->toBe('out_of_stock');
});

it('knows what was paid, changed and sold knowingly, each as itself', function (): void {
    // the order's snapshot is made with one argument after the other: money (#191) and stock (#199) must not change places
    $order = orderFromStore();
    $of = fn (): array => inWs($this->ws, function () use ($order): array {
        $o = app(OrderReader::class)->find($order->id);

        return [$o->amountPaid, $o->paidDiscount, $o->itemsEdited, $o->stockAccepted];
    });
    expect($of())->toBe([0, 0, false, false]);
    inWs($this->ws, fn () => app(ManageOrder::class)->depositPaid($order->id, 7000, null));
    expect($of())->toBe([7000, 0, false, false]);
    inWs($this->ws, fn () => app(ManageOrder::class)->acceptStock($order->id));
    expect($of())->toBe([7000, 0, false, true]);
    inWs($this->ws, fn () => app(ManageOrder::class)->paidOnline($order->id, 5000, 1000, 'link'));
    inWs($this->ws, fn () => app(ManageOrder::class)->addItem($order->id, new OrderItemInput('Belt', 1, 1000)));
    expect($of())->toBe([12000, 1000, true, true]);
});

it('leaves the decision to the team: a reminder on purpose makes the next yes count, and a person may confirm it, on the record', function (): void {
    $order = orderFromStore();
    stockSays(-1);
    yes($order);
    inboxAs([...$this->s['owner']['headers'], 'Idempotency-Key' => 'remind-1'])->postJson('/v1/confirmation/bulk', ['action' => 'remind', 'order_ids' => [$order->id]])->assertOk();
    expect(inWs($this->ws, fn () => $order->refresh()->stock_accepted_at))->not->toBeNull()
        ->and(yes($order)->status->value)->toBe('confirmed')->and(events($order, 'confirmed_short'))->toBe(0);

    $second = orderFromStore('S-2');
    inboxAs($this->s['owner']['headers'])->postJson("/v1/orders/{$second->id}/confirm")->assertOk();
    expect(events($second, 'confirmed_short'))->toBe(1);
});

it('takes a reminder as the team\'s decision also when the customer said yes in the shop, before any message', function (): void {
    $order = orderFromStore();
    stockSays(-1);
    inWs($this->ws, fn () => ConfirmationRun::query()->where('order_id', $order->id)->delete());
    inWs($this->ws, fn () => $order->refresh()->forceFill(['status' => 'new'])->save()); // nothing was asked yet
    expect(inWs($this->ws, fn () => app(ConfirmOrder::class)->byCustomer($order->id)))->toBe('stock');
    inboxAs([...$this->s['owner']['headers'], 'Idempotency-Key' => 'remind-2'])->postJson('/v1/confirmation/bulk', ['action' => 'remind', 'order_ids' => [$order->id]])->assertOk();
    expect(yes($order)->status->value)->toBe('confirmed');
});

it('holds an order an agent made only when they did not know: what they sold knowingly is confirmed', function (): void {
    inWs($this->ws, fn () => DB::table('commerce_products')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'source' => 'builtin', 'external_id' => 'B-1', 'title' => 'شنطة', 'status' => 'active', 'sku' => 'BAG-1', 'price' => 30000, 'currency' => 'EGP', 'stock' => 1, 'source_updated_at' => now()->subYear(), 'updated_at' => now()->subYear()]));
    $make = fn (int $quantity, bool $knowing): Order => inWs($this->ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Chat, null, null, '01012345678', 'Mona',
        new Address(raw: '12 شارع التحرير، الدقي، الجيزة'), [new OrderItemInput('شنطة', $quantity, 30000, 'BAG-1')], now(), stockAccepted: $knowing)));
    expect(yes($make(1, false))->status->value)->toBe('confirmed') // Trik's own number, however old: one is there
        ->and(yes($make(2, false))->needs_call_reason)->toBe('out_of_stock')
        ->and(yes($make(2, true))->status->value)->toBe('confirmed');
});

it('reads a store\'s number for an agent\'s order only while it is fresh and says something', function (int $stock, ?bool $tracked, int $hoursOld, bool $short): void {
    stockSays($stock, now()->subHours($hoursOld), ['variants' => json_encode([['external_id' => '701', 'title' => 'M', 'sku' => 'DRESS-1', 'price' => 90000, 'stock' => $stock, 'tracked' => $tracked]])]);
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Chat, null, null, '01012345678', 'Mona', new Address(raw: 'x'), [new OrderItemInput('فستان', 1, 90000, 'DRESS-1')], now())));
    expect(inWs($this->ws, fn () => app(OrderStock::class)->lines($order->id)))->toBe([['title' => 'فستان', 'variant' => null, 'quantity' => 1, 'short' => $short]]);

    // another workspace learns nothing of it
    $other = ownerWithWorkspace('Other')['workspace'];
    expect(inWs($other, fn () => app(OrderStock::class)->lines($order->id)))->toBe([]);
})->with([
    'sold out' => [0, true, 1, true],
    'Shopify\'s 0 for stock it may not count' => [0, null, 1, false],
    'an old number' => [0, true, 30, false],
    'there' => [2, true, 1, false],
]);

it('lets the AI agent say it itself', function (): void {
    $order = orderFromStore();
    stockSays(-1);
    expect(inWs($this->ws, fn () => app(ConfirmOrder::class)->byCustomer($order->id, 'ai_agent')))->toBe('stock')->and(textsToCustomer())->toBe([])
        ->and(inWs($this->ws, fn () => $order->refresh()->needs_call_reason))->toBe('out_of_stock');
});
