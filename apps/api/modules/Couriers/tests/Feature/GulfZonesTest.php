<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;

require_once __DIR__.'/../CouriersHelpers.php';

/* Courier zones in the Gulf (#296): shipments, the scorecard and the suggestion by Gulf region and area. */
beforeEach(function (): void {
    config(['trik.couriers.fake.enabled' => true, 'trik.couriers.fake.secret' => 'courier-secret', 'trik.features.couriers' => 'all', 'trik.couriers.suggest_min_shipments' => 1]);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Gulf Courier Store');
    $this->ws = $this->owner['workspace'];
});

function kuwaitOrder(string $ws, string $id, string $region = 'KW-HA', string $area = 'السالمية'): Order
{
    return inWs($ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, $id, '#'.$id, '+96550012345', 'Sara',
        new Address(raw: "{$area} شارع 10 منزل 12", area: $area, street: 'شارع 10', building: '12', country: 'KW', region: $region),
        [new OrderItemInput('عباية', 1, 12500)], now(), shipping: 1500, status: OrderStatus::Confirmed, currency: 'KWD')));
}

it('keeps the Gulf region on the shipment, routes the suggestion by it, and prints it on the label', function (): void {
    $account = cpConnect($this->owner['headers'])->json('data.id');
    $first = kuwaitOrder($this->ws, 'KW-1');
    $tracking = cpBook($this->owner['headers'], $first->id)->assertCreated()->json('data.tracking_number');
    $shipment = inWs($this->ws, fn () => Shipment::query()->sole());
    expect($shipment->governorate)->toBe('KW-HA')->and($shipment->area)->toBe('السالمية');

    // a Kuwaiti dinar has three decimals; the region is printed by name
    $pdf = (string) inboxAs($this->owner['headers'])->get("/v1/orders/{$first->id}/shipment/label")->assertOk()->getContent();
    expect($pdf)->toContain('KWD 14.000')->toContain('Hawalli');
    $html = (string) inboxAs($this->owner['headers'])->get("/v1/orders/{$first->id}/shipment/label?format=html")->assertOk()->getContent();
    expect($html)->toContain('محافظة حولي');

    $secret = inboxAs($this->owner['headers'])->patchJson("/v1/couriers/accounts/{$account}", ['rotate_webhook_secret' => true])->json('data.webhook_secret');
    cpWebhook($account, $secret, [cpEvent($tracking, 'DELIVERED')])->assertOk();

    inboxAs($this->owner['headers'])->getJson('/v1/couriers/scorecard?governorate=KW-HA&group=area')->assertOk()
        ->assertJsonPath('data.0.governorate', 'KW-HA')->assertJsonPath('data.0.area', 'السالمية')->assertJsonPath('data.0.delivered', 1);
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/scorecard?governorate=KW-ZZ')->assertUnprocessable();

    // the next order in the same area is routed on that history
    $next = kuwaitOrder($this->ws, 'KW-2');
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$next->id}/courier-suggestion")->assertOk()->assertJsonPath('data.basis', 'area');
    // another region of Kuwait: the region has no history, the overall level answers
    $other = kuwaitOrder($this->ws, 'KW-3', 'KW-AH', 'الفحيحيل');
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$other->id}/courier-suggestion")->assertOk()->assertJsonPath('data.basis', 'overall');
});
