<?php

declare(strict_types=1);

use App\Support\Privacy\DataSubject;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrdersPersonalData;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

function storeOrderAt(Address $address, string $id = 'A-1'): OrderInput
{
    return new OrderInput(OrderSource::Shopify, $id, '#'.$id, '01012345678', 'Mona', $address, [new OrderItemInput('فستان', 1, 90000)], now(), shipping: 5000);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
});

it('scores the address of every new order and shows what it read', function (): void {
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(storeOrderAt(new Address(raw: '12 شارع التحرير، الدقي عمارة 5'))));
    $data = inboxAs($this->owner['headers'])->getJson("/v1/orders/{$order->id}")->assertOk()->json('data');

    expect($data['address']['confidence'])->toBe(80)
        ->and($data['address']['raw'])->toBe('12 شارع التحرير، الدقي عمارة 5')
        ->and($data['address']['governorate'])->toBeNull() // the order keeps what the store sent; the parse is a suggestion
        ->and($data['address']['check']['suggestion'])->toMatchArray(['governorate' => 'GZ', 'area' => 'الدقي', 'street' => 'شارع التحرير', 'building' => '12'])
        ->and($data['address']['check']['district']['code'])->toBe('GZ.dokki')
        ->and($data['address']['check']['low'])->toBeFalse()
        ->and($data['address']['check']['reasons'][0])->toHaveKeys(['code', 'points', 'ar', 'en'])
        ->and($data['next_action'])->toBe('confirm');
});

it('asks for a fix when the confidence is low, and trusts an address a person fixed', function (): void {
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(storeOrderAt(new Address(raw: 'جنب الجامع'))));
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$order->id}")->assertOk()
        ->assertJsonPath('data.address.confidence', 15)->assertJsonPath('data.next_action', 'fix_address')->assertJsonPath('data.address.needs_fix', false);
    expect(inWs($this->ws, fn () => app(OrderReader::class)->find($order->id))->needsAddress())->toBeTrue();

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $fixed = inboxAs($agent['headers'])->patchJson("/v1/orders/{$order->id}", ['address' => [
        'governorate' => 'GZ', 'area' => 'الدقي', 'street' => 'شارع التحرير', 'building' => '12', 'landmark' => 'جنب الجامع',
    ]])->assertOk()->json('data');

    expect($fixed['next_action'])->toBe('confirm')
        ->and($fixed['address']['confidence'])->toBeGreaterThanOrEqual(60)
        ->and($fixed['address']['check']['governorate_source'])->toBe('structured');
});

it('scores again when the store changes the address, not on a redelivery', function (): void {
    $record = app(RecordOrder::class);
    $order = inWs($this->ws, fn () => $record->handle(storeOrderAt(new Address(raw: 'جنب الجامع'))));
    inWs($this->ws, fn () => $record->handle(storeOrderAt(new Address(raw: 'جنب الجامع'))));
    expect(inWs($this->ws, fn () => Order::query()->find($order->id)->address_confidence))->toBe(15);

    inWs($this->ws, fn () => $record->handle(storeOrderAt(new Address(raw: '5 Makram Ebeid St, Nasr City', governorate: Governorate::Cairo))));
    expect(inWs($this->ws, fn () => Order::query()->find($order->id)->address_confidence))->toBe(85);
});

it('forgets what it read when the customer\'s data is redacted', function (): void {
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(storeOrderAt(new Address(raw: '12 شارع التحرير، الدقي'))));
    inWs($this->ws, fn () => app(OrdersPersonalData::class)->redact(new DataSubject(['201012345678'], 'shopify')));

    $row = inWs($this->ws, fn () => Order::query()->find($order->id));
    expect($row->address_check)->toBeNull()->and($row->address_confidence)->toBeNull();
});
