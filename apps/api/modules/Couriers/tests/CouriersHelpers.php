<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Couriers\Infrastructure\Providers\FakeCourier;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;

/** WP20 courier tests: a confirmed order with a good address, in a workspace. */
function cpOrder(string $ws, string $id, ?OrderStatus $status = OrderStatus::Confirmed, Governorate $gov = Governorate::Giza, string $area = 'الدقي', string $phone = '01012345678'): Order
{
    return inWs($ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, $id, '#'.$id, $phone, 'Mona',
        new Address(raw: '12 شارع التحرير الدقي', governorate: $gov, area: $area, street: 'شارع التحرير', building: '12'),
        [new OrderItemInput('فستان', 2, 45000)], now(), shipping: 5000, status: $status)));
}

/** Connects the fake courier as an account; returns the API's answer (with the webhook secret). */
function cpConnect(array $headers, string $key = 'fake-key-123', array $extra = []): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'acct-'.uniqid()])->postJson('/v1/couriers/accounts', ['provider' => 'fake', 'credentials' => ['api_key' => $key], ...$extra]);
}

function cpBook(array $headers, string $order, array $body = []): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'book-'.uniqid()])->postJson("/v1/orders/{$order}/shipment", $body);
}

/** A tracking webhook to an account's own URL, signed with its secret. */
function cpWebhook(string $accountId, string $secret, array $events, string $provider = 'fake'): TestResponse
{
    $body = (string) json_encode(['events' => $events]);
    app('auth')->forgetGuards();

    return test()->flushHeaders()->call('POST', "/webhooks/couriers/{$provider}/{$accountId}", [], [], [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_COURIER_SIGNATURE' => FakeCourier::sign($body, $secret)], $body);
}

function cpEvent(string $tracking, string $status, ?string $id = null, ?string $at = null): array
{
    return ['id' => $id ?? uniqid('e', true), 'tracking_number' => $tracking, 'status' => $status, 'at' => $at ?? now()->toIso8601String()];
}
