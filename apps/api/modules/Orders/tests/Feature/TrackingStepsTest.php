<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Orders\Application\OrderTracking;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/* The order-tracking page (C1): when each step happened, and the shop's WhatsApp chat. */
beforeEach(function (): void {
    config(['trik.features.developer_api' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Track Store');
    $this->ws = $this->owner['workspace'];
    $this->order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('TS-1', '01012345678')));
    $this->token = OrderTracking::token($this->order->id, $this->ws);
});

function tsDelivery(string $ws, string $order, string $status, string $at): void
{
    inWs($ws, fn () => DB::table('orders_events')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'order_id' => $order, 'type' => 'delivery_status',
        'data' => json_encode(['status' => $status, 'by' => 'courier:fake']), 'created_at' => $at]));
}

it('gives the time of each step, the courier\'s first sightings included', function (): void {
    $res = $this->getJson("/v1/track/{$this->token}")->assertOk()->assertJsonPath('data.whatsapp_url', null);
    expect(collect($res->json('data.steps'))->pluck('key')->all())->toBe(['placed', 'confirmed', 'shipped', 'out_for_delivery', 'delivered'])
        ->and($res->json('data.steps.0.at'))->toBeString()->and($res->json('data.steps.1.at'))->toBeNull();

    inWs($this->ws, fn () => Order::query()->whereKey($this->order->id)->update(['confirmed_at' => '2026-12-20 10:00:00+00']));
    tsDelivery($this->ws, $this->order->id, 'in_transit', '2026-12-21 09:00:00+00');
    tsDelivery($this->ws, $this->order->id, 'out_for_delivery', '2026-12-22 08:00:00+00');
    tsDelivery($this->ws, $this->order->id, 'out_for_delivery', '2026-12-23 08:00:00+00'); // a second round: the first counts
    $steps = collect($this->getJson("/v1/track/{$this->token}")->assertOk()->json('data.steps'))->pluck('at', 'key');
    expect($steps['confirmed'])->toStartWith('2026-12-20T10:00:00')->and($steps['shipped'])->toStartWith('2026-12-21T09:00:00')
        ->and($steps['out_for_delivery'])->toStartWith('2026-12-22T08:00:00')->and($steps['delivered'])->toBeNull();
});

it('ends a cancelled order with its cancellation', function (): void {
    inWs($this->ws, fn () => Order::query()->whereKey($this->order->id)->update(['cancelled_at' => now(), 'status' => 'cancelled']));
    expect(collect($this->getJson("/v1/track/{$this->token}")->assertOk()->json('data.steps'))->pluck('key')->all())->toBe(['placed', 'cancelled']);
});

it('keeps the delivery of an order returned after it arrived', function (): void {
    inWs($this->ws, fn () => Order::query()->whereKey($this->order->id)->update(['delivered_at' => '2026-12-20 10:00:00+00', 'returned_at' => '2026-12-22 10:00:00+00', 'status' => 'returned']));
    expect(collect($this->getJson("/v1/track/{$this->token}")->assertOk()->json('data.steps'))->pluck('key')->all())->toBe(['placed', 'delivered', 'returned']);
});

it('links the shop\'s own WhatsApp number, never a test number', function (): void {
    $number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-TS', ['api_key' => 'k']));
    inWs($this->ws, fn () => WhatsAppNumber::query()->whereKey($number->id)->update(['display_phone_number' => '+20 100 000 1111']));
    $this->getJson("/v1/track/{$this->token}")->assertOk()->assertJsonPath('data.whatsapp_url', 'https://wa.me/201000001111?text='.rawurlencode('#TS-1'));
});

it('answers with couriers on, without the developer platform, and not with both off', function (): void {
    config(['trik.features.developer_api' => 'none', 'trik.features.couriers' => 'all', 'app.frontend_url' => 'https://app.example']);
    $this->getJson("/v1/track/{$this->token}")->assertOk();
    $page = fn () => inWs($this->ws, fn () => OrderTracking::pageUrl($this->order->id));
    expect($page())->toBe("https://app.example/track/{$this->token}");
    config(['trik.features.customer_pages' => 'none']);
    expect($page())->toBeNull();
    config(['trik.features.customer_pages' => 'all', 'trik.features.couriers' => 'none']);
    expect($page())->toBeNull();
    $this->getJson("/v1/track/{$this->token}")->assertNotFound();
});

it('says what is left to pay the courier, not only the total', function (): void {
    $left = fn (): mixed => $this->getJson("/v1/track/{$this->token}")->assertOk()->assertJsonPath('data.total', 95000)->json('data.remaining_on_delivery');
    expect($left())->toBe(95000);
    inWs($this->ws, fn () => Order::query()->whereKey($this->order->id)->update(['cod_amount' => 75000])); // a deposit of 200 was paid
    expect($left())->toBe(75000);
    inWs($this->ws, fn () => Order::query()->whereKey($this->order->id)->update(['delivered_at' => now(), 'status' => 'delivered']));
    expect($left())->toBe(0);
});
