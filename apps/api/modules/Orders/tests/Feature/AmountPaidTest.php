<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Confirmation\Infrastructure\Models\Upsell as UpsellOffer;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderItem;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;

/* What the courier collects: the total less what the customer paid, whatever happens to the order after (#191, #215). */

function storeOrderOf(string $ws, int $total, string $payment = 'cod', ?string $variant = 'M', int $paid = 0): Order
{
    return inWs($ws, fn (): Order => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, 'P-1', '#P1', '01012345678', 'Mona', new Address(raw: 'x'),
        [new OrderItemInput('Dress', 1, $total, 'D', $variant)], now(), paymentMethod: $payment, paid: $paid)));
}

/** @return array{0: string, 1: int, 2: int} payment method, total, cash to collect */
function moneyOf(string $ws): array
{
    $o = inWs($ws, fn (): Order => Order::query()->sole());

    return [$o->payment_method, $o->total, $o->cod_amount];
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->ws = ownerWithWorkspace('Laila Fashion')['workspace'];
    $this->manage = fn (Closure $fn) => inWs($this->ws, fn () => $fn(app(ManageOrder::class), Order::query()->sole()->id));
});

it('counts every payment, through a store update and an item change', function (): void {
    storeOrderOf($this->ws, 100000);
    ($this->manage)(fn (ManageOrder $m, string $id) => $m->depositPaid($id, 20000, null));
    ($this->manage)(fn (ManageOrder $m, string $id) => $m->depositPaid($id, 10000, null));
    expect(moneyOf($this->ws))->toBe(['cod', 100000, 70000]);
    storeOrderOf($this->ws, 120000);
    expect(moneyOf($this->ws))->toBe(['cod', 120000, 90000]);

    ($this->manage)(fn (ManageOrder $m, string $id) => $m->paidOnline($id, 85000, 5000, 'link'));
    expect(moneyOf($this->ws))->toBe(['prepaid', 115000, 0]);
    storeOrderOf($this->ws, 120000); // the store knows of none of it
    expect(moneyOf($this->ws))->toBe(['prepaid', 115000, 0]);
    storeOrderOf($this->ws, 130000); // somebody added something there: only that is left
    expect(moneyOf($this->ws))->toBe(['cod', 125000, 10000]);
});

it('collects what is added to an order the store says is paid, and never gives it away or asks twice', function (): void {
    storeOrderOf($this->ws, 50000, 'prepaid');
    expect(moneyOf($this->ws))->toBe(['prepaid', 50000, 0]);
    ($this->manage)(fn (ManageOrder $m, string $id) => $m->addItem($id, new OrderItemInput('Belt', 1, 15000)));
    expect(moneyOf($this->ws))->toBe(['cod', 65000, 15000]);
    ($this->manage)(fn (ManageOrder $m, string $id) => $m->editItems($id, [new OrderItemInput('Dress', 1, 40000)], null, null, null));
    expect(moneyOf($this->ws)[2])->toBe(0);
    ($this->manage)(fn (ManageOrder $m, string $id) => $m->editItems($id, [new OrderItemInput('Dress', 1, 60000)], null, null, null));
    expect(moneyOf($this->ws)[2])->toBe(10000);
});

it('takes off what the store says is paid already, once, also when Trik told it', function (): void {
    storeOrderOf($this->ws, 100000, paid: 30000);
    expect(moneyOf($this->ws))->toBe(['cod', 100000, 70000]);
    ($this->manage)(fn (ManageOrder $m, string $id) => $m->depositPaid($id, 20000, null));
    storeOrderOf($this->ws, 100000, paid: 50000);
    expect(moneyOf($this->ws))->toBe(['cod', 100000, 50000]);
});

it('takes another size from the store, also when nothing about the money changed', function (): void {
    storeOrderOf($this->ws, 100000, variant: 'M');
    storeOrderOf($this->ws, 100000, variant: 'L');
    expect(inWs($this->ws, fn () => OrderItem::query()->sole()->variant))->toBe('L');
});

it('keeps items changed in Trik until the store has them, then the add-on counts as in the store', function (): void {
    $order = storeOrderOf($this->ws, 100000);
    inWs($this->ws, function () use ($order): void {
        app(ManageOrder::class)->addItem($order->id, new OrderItemInput('Belt', 1, 15000));
        UpsellOffer::query()->create(['order_id' => $order->id, 'run_id' => (string) Str::uuid7(), 'status' => 'accepted', 'title' => 'Belt', 'price' => 15000, 'currency' => 'EGP', 'store_synced' => false, 'offered_at' => now()]);
    });
    storeOrderOf($this->ws, 100000);
    expect(moneyOf($this->ws)[1])->toBe(115000)->and(inWs($this->ws, fn () => UpsellOffer::query()->sole()->store_synced))->toBeFalse();

    $edit = inWs($this->ws, fn () => app(OrderReader::class)->itemsEdit($order->id));
    expect(array_column($edit->baseLines, 'title'))->toBe(['Dress'])->and($edit->storeTotal)->toBe(115000);
    inWs($this->ws, fn () => app(ManageOrder::class)->itemsSynced($order->id, $edit));
    expect(inWs($this->ws, fn () => UpsellOffer::query()->sole()->store_synced))->toBeTrue()
        ->and(inWs($this->ws, fn () => app(OrderReader::class)->itemsEdit($order->id)))->toBeNull();

    // another workspace never sees the change
    $other = ownerWithWorkspace('Other')['workspace'];
    expect(inWs($other, fn () => app(OrderReader::class)->itemsEdit($order->id)))->toBeNull();
});
