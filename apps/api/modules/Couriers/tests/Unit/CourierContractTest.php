<?php

declare(strict_types=1);

use Modules\Couriers\Application\Contracts\InvalidWebhook;
use Modules\Couriers\Domain\ReviewRating;
use Modules\Couriers\Infrastructure\Providers\FakeCourier;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;

it('normalises the fake courier\'s statuses, and keeps the ones that change nothing', function (): void {
    $updates = (new FakeCourier)->parseWebhook(['events' => [
        ['id' => 'a', 'tracking_number' => 'FAKE1', 'status' => 'at_hub', 'at' => '2026-12-17T10:00:00Z'],
        ['id' => 'b', 'tracking_number' => 'FAKE1', 'status' => 'CUSTOMER_UNREACHABLE'],
        ['id' => 'c', 'tracking_number' => 'FAKE1', 'status' => 'RETURNED_TO_SENDER'],
        ['id' => 'd', 'tracking_number' => 'FAKE1', 'status' => 'LABEL_CREATED'],
    ]]);

    expect(array_map(fn ($u) => $u->status, $updates))->toBe([DeliveryStatus::InTransit, DeliveryStatus::FailedAttempt, DeliveryStatus::Returned, null])
        ->and($updates[0]->rawStatus)->toBe('AT_HUB')
        ->and($updates[0]->occurredAt->format(DATE_ATOM))->toBe('2026-12-17T10:00:00+00:00');
});

it('refuses payloads that are not the fake courier\'s, and webhooks it did not sign', function (array $payload): void {
    expect(fn () => (new FakeCourier)->parseWebhook($payload))->toThrow(InvalidWebhook::class);
})->with([
    'no events' => [[]],
    'not a list' => [['events' => ['a' => 1]]],
    'missing id' => [['events' => [['tracking_number' => 'x', 'status' => 'DELIVERED']]]],
    'bad date' => [['events' => [['id' => 'a', 'tracking_number' => 'x', 'status' => 'DELIVERED', 'at' => 'yesterday-ish']]]],
    'too many' => [['events' => array_fill(0, 101, ['id' => 'a', 'tracking_number' => 'x', 'status' => 'DELIVERED'])]],
]);

it('moves the delivery status forward only, except between a failed attempt and the next round', function (): void {
    expect(DeliveryStatus::OutForDelivery->follows(null))->toBeTrue()
        ->and(DeliveryStatus::InTransit->follows(DeliveryStatus::OutForDelivery))->toBeFalse()
        ->and(DeliveryStatus::FailedAttempt->follows(DeliveryStatus::OutForDelivery))->toBeTrue()
        ->and(DeliveryStatus::OutForDelivery->follows(DeliveryStatus::FailedAttempt))->toBeTrue()
        ->and(DeliveryStatus::Delivered->follows(DeliveryStatus::Delivered))->toBeFalse()
        ->and(DeliveryStatus::PickedUp->follows(DeliveryStatus::Delivered))->toBeFalse()
        ->and(DeliveryStatus::Returned->follows(DeliveryStatus::Delivered))->toBeTrue()
        ->and(DeliveryStatus::OutForDelivery->orderStatus())->toBe(OrderStatus::Shipped)
        ->and(DeliveryStatus::fromOrderStatus(OrderStatus::Confirmed))->toBeNull();
});

it('reads only its own review payloads', function (): void {
    $id = '0193b6c4-1111-7222-8333-944455556666';
    expect(ReviewRating::parse(ReviewRating::Bad->payload($id)))->toBe([ReviewRating::Bad, $id])
        ->and(ReviewRating::parse("trik:c1:confirm:{$id}"))->toBeNull()
        ->and(ReviewRating::parse("trik:r1:great:{$id}"))->toBeNull()
        ->and(ReviewRating::parse(null))->toBeNull();
});
