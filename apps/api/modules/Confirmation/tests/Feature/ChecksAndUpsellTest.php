<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Confirmation\Application\UpsellStats;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Confirmation\Infrastructure\Models\Upsell;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Infrastructure\Models\Message;

/* Duplicate and fake order checks (#198) and the upsell after Confirm (#188). */
beforeEach(function (): void {
    config(['trik.features.order_checks' => 'all', 'trik.features.call_queue' => 'all', 'trik.features.upsell' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
});

function orderOf(string $ws, string $id): Order
{
    return inWs($ws, fn (): Order => Order::query()->findOrFail($id));
}

it('flags a repeated phone or address within the window, and holds or calls as the seller chose', function (string $action): void {
    $s = confirmationWorkspace('Checks Store', ['checks' => ['enabled' => true, 'duplicate_window_hours' => 24, 'duplicate_action' => $action]]);
    $first = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('K-1')));
    $again = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('K-2')));
    $sameAddress = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('K-3', phone: '01099887766')));

    expect(orderOf($s['ws'], $first->id)->checks)->toBeNull();
    $row = orderOf($s['ws'], $again->id);
    $detail = inWs($s['ws'], fn () => DB::table('orders_events')->where('order_id', $again->id)->where('type', 'order_checks')->value('data'));
    expect($row->checks)->toBe(['duplicate_phone'])
        ->and(json_decode((string) $detail, true))->toMatchArray(['found' => ['duplicate_phone'], 'same_phone' => ['#K-1'], 'window_hours' => 24])
        ->and(orderOf($s['ws'], $sameAddress->id)->checks)->toBe(['duplicate_address']);
    $api = inboxAs($s['owner']['headers'])->getJson("/v1/orders/{$again->id}")->assertOk();
    expect($api->json('data.checks'))->toBe(['duplicate_phone']);

    $messages = inWs($s['ws'], fn () => Message::query()->count());
    match ($action) {
        'flag' => expect($messages)->toBe(3)->and($row->held_at)->toBeNull(),
        'call' => expect($messages)->toBe(1)->and($row->held_at)->toBeNull()->and(inWs($s['ws'], fn () => Call::query()->where('order_id', $again->id)->sole()->reason))->toBe('duplicate'),
        'hold' => expect($messages)->toBe(1)->and($row->hold_reason)->toBe('duplicate'),
    };
})->with(['flag', 'call', 'hold']);

it('sends an impossible number to a person instead of WhatsApp, and does nothing with the checks off', function (): void {
    $s = confirmationWorkspace('Checks Store', ['checks' => ['enabled' => true]]);
    $bad = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('F-1', phone: '01311111111')));
    expect(orderOf($s['ws'], $bad->id)->checks)->toBe(['invalid_number'])
        ->and(inWs($s['ws'], fn () => Message::query()->count()))->toBe(0)
        ->and(inWs($s['ws'], fn () => ConfirmationRun::query()->sole()->outcome))->toBe('invalid_number');

    config(['trik.features.order_checks' => 'none']);
    $other = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('F-2')));
    $twice = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('F-3')));
    expect(orderOf($s['ws'], $twice->id)->checks)->toBeNull()->and(orderOf($s['ws'], $other->id)->checks)->toBeNull();
});

it('offers one add-on after the customer confirms, and adds it to the same order', function (): void {
    $s = confirmationWorkspace('Upsell Store', ['upsell' => ['enabled' => true, 'offers' => [
        ['title' => 'فستان', 'sku' => 'DRESS-1', 'price' => 90000], // the order has it already: skipped
        ['title' => 'حزام جلد', 'sku' => 'BELT-1', 'price' => 15000],
    ]]]);
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('U-1')));
    $run = inWs($s['ws'], fn () => ConfirmationRun::query()->sole());
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");

    $offer = inWs($s['ws'], fn () => Message::query()->where('type', 'interactive')->sole());
    expect(json_encode($offer->body, JSON_UNESCAPED_UNICODE))->toContain('حزام جلد')->toContain('150')->toContain("trik:c1:upsell_add:{$run->id}");

    // another number can't take the offer
    tapButton($s['number'], "trik:c1:upsell_add:{$run->id}", from: '201099999999');
    expect(inWs($s['ws'], fn () => Upsell::query()->sole()->status))->toBe('offered');

    tapButton($s['number'], "trik:c1:upsell_add:{$run->id}");
    tapButton($s['number'], "trik:c1:upsell_add:{$run->id}"); // twice: once

    $row = orderOf($s['ws'], $order->id);
    expect($row->status->value)->toBe('confirmed')
        ->and($row->total)->toBe(95000 + 15000)
        ->and(inWs($s['ws'], fn () => $row->items()->count()))->toBe(2)
        ->and(inWs($s['ws'], fn () => Upsell::query()->sole()))->status->toBe('accepted')->store_synced->toBeFalse();

    $stats = inWs($s['ws'], fn () => app(UpsellStats::class)->between(now()->subDay(), now()->addMinute()));
    expect($stats)->toMatchArray(['offered' => 1, 'accepted' => 1, 'declined' => 0, 'not_in_store' => 1, 'added' => ['EGP' => 15000]]);

    // the store has the order's items now, the add-on with them
    inWs($s['ws'], fn () => app(ManageOrder::class)->itemsSynced($order->id, app(OrderReader::class)->itemsEdit($order->id)));
    expect(inWs($s['ws'], fn () => Upsell::query()->sole()->store_synced))->toBeTrue();
});

it('records a "no thanks", and never offers with the upsell off', function (): void {
    $s = confirmationWorkspace('Upsell Store', ['upsell' => ['enabled' => true, 'offers' => [['title' => 'Belt', 'price' => 15000]]]]);
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('N-1')));
    $run = inWs($s['ws'], fn () => ConfirmationRun::query()->sole());
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");
    tapButton($s['number'], "trik:c1:upsell_no:{$run->id}");
    expect(inWs($s['ws'], fn () => Upsell::query()->sole()->status))->toBe('declined')
        ->and(orderOf($s['ws'], $order->id)->total)->toBe(95000);

    config(['trik.features.upsell' => 'none']);
    $next = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('N-2', phone: '01055555556')));
    $run2 = inWs($s['ws'], fn () => ConfirmationRun::query()->where('order_id', $next->id)->sole());
    tapButton($s['number'], "trik:c1:confirm:{$run2->id}", from: '201055555556');
    expect(inWs($s['ws'], fn () => Upsell::query()->count()))->toBe(1);
});
