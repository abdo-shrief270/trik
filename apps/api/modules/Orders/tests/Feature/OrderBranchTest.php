<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;

/*
 * An address change that no branch serves takes the order out of its old branch, or to the fallback branch when the
 * workspace has one (#291 review follow-up); each move is on the order's timeline.
 */

function branchedOrder(string $ws, Address $address, string $id = 'BR-1'): Order
{
    return inWs($ws, fn (): Order => app(RecordOrder::class)->handle(
        new OrderInput(OrderSource::Shopify, $id, '#'.$id, '01012345678', 'Mona', $address, [new OrderItemInput('فستان', 1, 90000)], now()),
    ));
}

/** @return array<string, mixed>|null the data of the order's latest timeline entry of that type */
function branchEntry(string $ws, string $orderId, string $type): ?array
{
    return inWs($ws, function () use ($orderId, $type): ?array {
        $data = DB::table('orders_events')->where('order_id', $orderId)->where('type', $type)->orderByDesc('created_at')->orderByDesc('id')->value('data');

        return is_string($data) ? json_decode($data, true) : null;
    });
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    config(['trik.features.branches' => 'all']);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->giza = inboxAs($this->owner['headers'])->postJson('/v1/team/branches', ['name' => 'Giza', 'regions' => ['GZ']])->assertCreated()->json('data.id');
    $this->gizaAddress = new Address(governorate: Governorate::Giza, area: 'الهرم', street: 'فيصل', building: '3');
});

it('clears the branch when an agent moves the address out of every branch, and says so on the timeline', function (): void {
    $order = branchedOrder($this->ws, $this->gizaAddress);
    expect($order->branch_id)->toBe($this->giza);

    inboxAs($this->owner['headers'])->patchJson("/v1/orders/{$order->id}", ['address' => ['governorate' => 'ALX', 'area' => 'سموحة', 'street' => 'شارع فوزي معاذ']])
        ->assertOk()->assertJsonPath('data.branch_id', null);

    expect(inWs($this->ws, fn () => Order::query()->find($order->id)?->branch_id))->toBeNull()
        ->and(branchEntry($this->ws, $order->id, 'address_fixed')['branch'] ?? null)->toEqual(['from' => $this->giza, 'to' => null]);

    // and back into Giza: routed again, on the timeline too
    inboxAs($this->owner['headers'])->patchJson("/v1/orders/{$order->id}", ['address' => ['governorate' => 'GZ', 'area' => 'الهرم', 'street' => 'فيصل']])
        ->assertOk()->assertJsonPath('data.branch_id', $this->giza);
    expect(branchEntry($this->ws, $order->id, 'address_fixed')['branch'] ?? null)->toEqual(['from' => null, 'to' => $this->giza]);
});

it('routes to the fallback branch when the workspace has one', function (): void {
    $main = inboxAs($this->owner['headers'])->postJson('/v1/team/branches', ['name' => 'Main', 'fallback' => true])->assertCreated()->json('data.id');
    $order = branchedOrder($this->ws, $this->gizaAddress);

    inboxAs($this->owner['headers'])->patchJson("/v1/orders/{$order->id}", ['address' => ['governorate' => 'ALX', 'area' => 'سموحة', 'street' => 'شارع فوزي معاذ']])
        ->assertOk()->assertJsonPath('data.branch_id', $main);
    expect(branchEntry($this->ws, $order->id, 'address_fixed')['branch'] ?? null)->toEqual(['from' => $this->giza, 'to' => $main]);
});

it('clears the branch when the store changes the address to one no branch serves', function (): void {
    $order = branchedOrder($this->ws, $this->gizaAddress);
    branchedOrder($this->ws, new Address(governorate: Governorate::Alexandria, area: 'سموحة', street: 'شارع فوزي معاذ', building: '1'));

    expect(inWs($this->ws, fn () => Order::query()->find($order->id)?->branch_id))->toBeNull()
        ->and(branchEntry($this->ws, $order->id, 'updated'))->toEqual(['by' => 'shopify', 'branch' => ['from' => $this->giza, 'to' => null]]);

    // a redelivery with the same address changes nothing: no new entry
    $entries = inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $order->id)->count());
    branchedOrder($this->ws, new Address(governorate: Governorate::Alexandria, area: 'سموحة', street: 'شارع فوزي معاذ', building: '1'));
    expect(inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $order->id)->count()))->toBe($entries);
});

it('leaves the branch alone while branch routing is off', function (): void {
    $order = branchedOrder($this->ws, $this->gizaAddress);
    config(['trik.features.branches' => 'none']);

    inboxAs($this->owner['headers'])->patchJson("/v1/orders/{$order->id}", ['address' => ['governorate' => 'ALX', 'area' => 'سموحة', 'street' => 'شارع فوزي معاذ']])
        ->assertOk();
    expect(inWs($this->ws, fn () => Order::query()->find($order->id)?->branch_id))->toBe($this->giza)
        ->and(branchEntry($this->ws, $order->id, 'address_fixed'))->not->toHaveKey('branch');
});

it("never routes to another workspace's fallback, nor lets another workspace move the order", function (): void {
    $other = ownerWithWorkspace('Other Store');
    inboxAs($other['headers'])->postJson('/v1/team/branches', ['name' => 'Theirs', 'fallback' => true])->assertCreated();
    $order = branchedOrder($this->ws, $this->gizaAddress);

    // IDOR: the other workspace can't touch the order
    inboxAs($other['headers'])->patchJson("/v1/orders/{$order->id}", ['address' => ['governorate' => 'ALX', 'area' => 'سموحة', 'street' => 'x']])->assertNotFound();
    expect(inWs($this->ws, fn () => Order::query()->find($order->id)?->branch_id))->toBe($this->giza);

    // this workspace has no fallback: the other's isn't used
    inboxAs($this->owner['headers'])->patchJson("/v1/orders/{$order->id}", ['address' => ['governorate' => 'ALX', 'area' => 'سموحة', 'street' => 'شارع فوزي معاذ']])
        ->assertOk()->assertJsonPath('data.branch_id', null);
});
