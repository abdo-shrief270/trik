<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Modules\Addresses\Domain\Address;
use Modules\Automations\Application\RunFacts;
use Modules\Automations\Domain\Placeholders;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderTracking;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;

require_once __DIR__.'/../AutomationsHelpers.php';

/*
 * Courier event triggers (#568, WP20): the courier's tracking reaches Automations through Orders' OrderDeliveryChanged.
 */
beforeEach(function (): void {
    config(['campaigns.quiet_hours' => '22:00-09:00', 'campaigns.timezone' => 'Africa/Cairo']);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Africa/Cairo'));
    $this->a = autoWorkspace();
    $this->order = (string) inWs($this->a['ws'], fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, 'CT-1', '#CT-1', '01022220009', 'Mona Ali',
        new Address(raw: '12 شارع التحرير، الدقي، الجيزة'), [new OrderItemInput('فستان', 1, 90000)], now(), shipping: 5000, status: OrderStatus::Confirmed))->id);
});

function courierSaid(string $ws, string $order, DeliveryStatus $status): void
{
    inWs($ws, fn () => app(ManageOrder::class)->recordDelivery($order, $status, 'courier:fake'));
}

it('starts a run on each failed delivery attempt and each delivery round', function (): void {
    $failed = autoLive($this->a['headers'], ['trigger' => ['type' => 'order_delivery_failed'], 'steps' => [
        ['id' => 'tell', 'type' => 'send_template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['{{contact.first_name}}', '{{order.number}}']]],
    ]], 'Failed attempt');
    $out = autoLive($this->a['headers'], ['trigger' => ['type' => 'order_out_for_delivery'], 'steps' => [
        ['id' => 'tell', 'type' => 'send_template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['{{contact.first_name}}', '{{order.number}}']]],
    ]], 'Out for delivery');

    courierSaid($this->a['ws'], $this->order, DeliveryStatus::OutForDelivery);
    courierSaid($this->a['ws'], $this->order, DeliveryStatus::FailedAttempt);
    courierSaid($this->a['ws'], $this->order, DeliveryStatus::FailedAttempt); // repeated: no new event, no new run
    courierSaid($this->a['ws'], $this->order, DeliveryStatus::OutForDelivery); // the next round
    courierSaid($this->a['ws'], $this->order, DeliveryStatus::FailedAttempt);

    $failedRuns = autoRuns($this->a['ws'], $failed);
    expect($failedRuns)->toHaveCount(2)
        ->and($failedRuns[0]->trigger_key)->toStartWith("order:{$this->order}:order_delivery_failed:")
        ->and($failedRuns[0]->trigger_key)->not->toBe($failedRuns[1]->trigger_key)
        ->and(autoRuns($this->a['ws'], $out))->toHaveCount(2)
        ->and(autoSent($this->a['ws'], '201022220009'))->toHaveCount(4);
});

it('accepts the courier triggers in a definition and starts nothing without the automations flag', function (): void {
    autoCreate($this->a['headers'], ['trigger' => ['type' => 'order_delivery_failed'], 'steps' => [['id' => 's', 'type' => 'stop']]])->assertCreated();
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'order_delivery_failed'], 'steps' => [['id' => 's', 'type' => 'stop']]], 'Off');
    config(['trik.features.automations' => 'none']);
    courierSaid($this->a['ws'], $this->order, DeliveryStatus::FailedAttempt);
    expect(autoRuns($this->a['ws'], $id))->toBe([]);
});

it('fills Trik\'s own tracking page, and the courier\'s address while the pages are off', function (): void {
    config(['trik.features.couriers' => 'all', 'app.frontend_url' => 'https://app.example']);
    inWs($this->a['ws'], fn () => Order::query()->whereKey($this->order)->update(['tracking_url' => 'https://courier.example/T1']));
    $vars = fn () => inWs($this->a['ws'], fn () => (new RunFacts((string) Order::query()->findOrFail($this->order)->contact_id, ['order_id' => $this->order]))->variables(['order.tracking_page', 'order.tracking_url']));
    expect($vars())->toBe(['order.tracking_page' => 'https://app.example/track/'.OrderTracking::token($this->order, $this->a['ws']), 'order.tracking_url' => 'https://courier.example/T1']);
    config(['trik.features.customer_pages' => 'none']);
    expect($vars()['order.tracking_page'])->toBe('https://courier.example/T1');
    expect(Placeholders::unknown('{{order.tracking_page}}'))->toBe([]);
});
