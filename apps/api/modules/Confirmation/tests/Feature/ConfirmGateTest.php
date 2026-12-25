<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\Addresses\Domain\Address;
use Modules\Confirmation\Application\ConfirmOrder;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Payments\Infrastructure\Models\Deposit;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Infrastructure\Models\Message;

/*
 * Every yes a customer gives (a button, their address after Confirm, the AI agent, a paid deposit) passes the same checks
 * in ConfirmOrder: the address, a hold, the risk action, the deposit; then the order is confirmed, once. A first order
 * scores 35 with a good address.
 */
beforeEach(function (): void {
    config(['trik.features.risk' => 'all', 'trik.features.risk_actions' => 'all', 'trik.features.deposits' => 'all', 'trik.features.call_queue' => 'all', 'trik.features.deposit_links' => 'none']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    Storage::fake('local');
});

/** @return array<string, mixed> a shop that asks for addresses in chat, with these risk lines */
function gateShop(array $lines): array
{
    return confirmationWorkspace('Gate Store', ['address_capture' => true, 'risk_actions' => ['deposit_at' => null, 'call_at' => null, 'hold_at' => null, ...$lines]]);
}

function gateLines(array $s, array $lines): void
{
    inboxAs($s['owner']['headers'])->putJson('/v1/confirmation/settings', ['risk_actions' => $lines])->assertOk();
}

/** An order whose address can't be placed, and its run. */
function gateOrder(array $s, string $raw = 'جنب الجامع'): ConfirmationRun
{
    return inWs($s['ws'], function () use ($raw): ConfirmationRun {
        app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, 'GT-1', '#GT-1', '01012345678', 'Mona', new Address(raw: $raw), [new OrderItemInput('فستان', 1, 90000)], now(), shipping: 5000));

        return ConfirmationRun::query()->sole();
    });
}

function gateRow(array $s): Order
{
    return inWs($s['ws'], fn (): Order => Order::query()->sole());
}

/** @return list<string> */
function gateTexts(array $s): array
{
    return inWs($s['ws'], fn (): array => Message::query()->where('direction', 'out')->where('type', 'text')->orderBy('created_at')->orderBy('id')->get()->map(fn (Message $m): string => $m->body['text']['body'])->all());
}

const GOOD_ADDRESS = '١٢ ش التحرير الدقي عمارة ٥ الدور ٣';

it('asks for the deposit when the customer who tapped Confirm sends the address', function (): void {
    $s = gateShop(['deposit_at' => 30]);
    $run = gateOrder($s);
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");
    expect(gateRow($s)->risk_action)->toBe('deposit')->and(gateRow($s)->status->value)->toBe('confirming');

    deliver($s['number'], customerWrites(text: GOOD_ADDRESS, id: 'wamid.G1'));

    expect(gateRow($s))->status->value->toBe('awaiting_deposit')->deposit_status->toBe('requested')
        ->and(inWs($s['ws'], fn () => $run->refresh()->outcome))->toBe('deposit_requested')
        ->and(inWs($s['ws'], fn () => Deposit::query()->count()))->toBe(1)
        ->and(implode("\n", gateTexts($s)))->toContain('190')->not->toContain('تم تأكيد طلبك');
});

it('holds the order, or sends it to a call, when its risk reaches that line by the time the address arrives', function (string $line): void {
    $s = gateShop(['deposit_at' => null]);
    $run = gateOrder($s);
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");
    gateLines($s, [$line.'_at' => 30]); // the same as a score that rose meanwhile

    deliver($s['number'], customerWrites(text: GOOD_ADDRESS, id: 'wamid.G2'));

    $order = gateRow($s);
    expect($order->status->value)->toBe('confirming')
        ->and($order->risk_action)->toBe($line)
        ->and($order->held_at !== null)->toBe($line === 'hold')
        ->and($order->needs_call_reason)->toBe('risk_'.$line)
        ->and(inWs($s['ws'], fn () => $run->refresh()->status->value))->toBe('escalated')
        ->and(inWs($s['ws'], fn () => Call::query()->sole()->reason))->toBe('risk_'.$line)
        ->and(implode("\n", gateTexts($s)))->not->toContain('تم تأكيد طلبك');
})->with(['hold', 'call']);

it('scores the order again with the address the customer sent, so the old one no longer counts against them', function (): void {
    $late = now('Africa/Cairo')->hour < 6 ? 5 : 0; // the score's own `late_night`: this test also runs at night
    $s = gateShop([]);
    $run = gateOrder($s);
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");
    expect(gateRow($s)->risk_score)->toBeGreaterThan(40 + $late);
    gateLines($s, ['hold_at' => 40 + $late]); // over the score of a good address (35), under the old one's

    deliver($s['number'], customerWrites(text: GOOD_ADDRESS, id: 'wamid.G3'));
    expect(gateRow($s))->status->value->toBe('confirmed')->risk_score->toBe(35 + $late)->held_at->toBeNull();
});

it('never asks for money on an order that is on hold', function (): void {
    $s = gateShop(['deposit_at' => 30]);
    $run = gateOrder($s, '12 شارع التحرير، الدقي، الجيزة');
    inWs($s['ws'], fn () => DB::table('orders_orders')->update(['held_at' => now(), 'hold_reason' => 'duplicate']));

    tapButton($s['number'], "trik:c1:confirm:{$run->id}");

    expect(gateRow($s))->deposit_status->toBeNull()->status->value->toBe('confirming')->needs_call_reason->toBe('order-on-hold')
        ->and(inWs($s['ws'], fn () => Deposit::query()->count()))->toBe(0);
});

it('holds a paid order whose risk rose while it waited for the deposit', function (): void {
    $s = gateShop(['deposit_at' => 30]);
    $run = gateOrder($s, '12 شارع التحرير، الدقي، الجيزة');
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");
    expect(gateRow($s)->status->value)->toBe('awaiting_deposit');
    gateLines($s, ['deposit_at' => 20, 'hold_at' => 30]);

    $id = gateRow($s)->id;
    inboxAs($s['owner']['headers'])->post("/v1/orders/{$id}/deposit/received", ['via' => 'wallet', 'proof' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json'])->assertOk();
    expect(gateRow($s))->status->value->toBe('awaiting_deposit')->deposit_status->toBe('paid')->held_at->not->toBeNull()->needs_call_reason->toBe('risk_hold');

    // a person releases it and confirms on purpose
    inboxAs($s['owner']['headers'])->postJson("/v1/orders/{$id}/hold/release", ['note' => 'called'])->assertOk();
    inboxAs($s['owner']['headers'])->postJson("/v1/orders/{$id}/confirm")->assertOk();
    expect(gateRow($s)->status->value)->toBe('confirmed');
});

it('confirms once: a second yes finds the order settled and changes nothing', function (): void {
    $s = gateShop(['deposit_at' => 30]);
    gateOrder($s, '12 شارع التحرير، الدقي، الجيزة');
    $id = gateRow($s)->id;
    $yes = fn (): string => inWs($s['ws'], fn (): string => app(ConfirmOrder::class)->byCustomer($id));

    expect($yes())->toBe('deposit')->and($yes())->toBe('deposit')
        ->and(inWs($s['ws'], fn () => Deposit::query()->count()))->toBe(1);

    inboxAs($s['owner']['headers'])->postJson("/v1/orders/{$id}/deposit/waive", ['reason' => 'regular customer'])->assertOk();
    expect($yes())->toBe('confirmed')->and($yes())->toBe('confirmed')
        ->and(inWs($s['ws'], fn () => DB::table('orders_events')->where('type', 'status_changed')->where('data->to', 'confirmed')->count()))->toBe(1);

    inboxAs($s['owner']['headers'])->postJson("/v1/orders/{$id}/cancel", [])->assertOk();
    expect($yes())->toBe('settled')->and(gateRow($s)->status->value)->toBe('cancelled');
});

it('lets the team confirm on purpose, one order or many, past the risk line', function (): void {
    $s = gateShop(['deposit_at' => 30]);
    gateOrder($s, '12 شارع التحرير، الدقي، الجيزة');
    $id = gateRow($s)->id;
    inboxAs([...$s['owner']['headers'], 'Idempotency-Key' => 'b-1'])->postJson('/v1/confirmation/bulk', ['action' => 'confirm', 'order_ids' => [$id]])->assertOk()->assertJsonPath('data.0.result', 'ok');
    expect(gateRow($s))->status->value->toBe('confirmed')->deposit_status->toBeNull();
});

it('keeps an order that needs a call with a person when the customer taps Confirm again', function (): void {
    $s = gateShop([]);
    $run = gateOrder($s, '12 شارع التحرير، الدقي، الجيزة');
    gateLines($s, ['call_at' => 30]); // the same as a score that rose meanwhile
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");

    expect(gateRow($s))->status->value->toBe('confirming')->needs_call_reason->toBe('risk_call')
        ->and(inWs($s['ws'], fn () => DB::table('orders_events')->where('type', 'confirmation_escalated')->count()))->toBe(1);

    // the team chose WhatsApp instead of the call: their yes counts now
    inboxAs([...$s['owner']['headers'], 'Idempotency-Key' => 'r-1'])->postJson('/v1/confirmation/bulk', ['action' => 'remind', 'order_ids' => [gateRow($s)->id]])->assertOk()->assertJsonPath('data.0.result', 'sent');
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");
    expect(gateRow($s)->status->value)->toBe('confirmed');
});

it('thanks the customer once when they tap Confirm twice on an order the team confirmed', function (): void {
    $s = gateShop([]);
    $run = gateOrder($s, '12 شارع التحرير، الدقي، الجيزة');
    $id = gateRow($s)->id;
    inboxAs([...$s['owner']['headers'], 'Idempotency-Key' => 'c-1'])->postJson('/v1/confirmation/bulk', ['action' => 'call', 'order_ids' => [$id]])->assertOk();
    inboxAs($s['owner']['headers'])->postJson("/v1/orders/{$id}/confirm")->assertOk();

    tapButton($s['number'], "trik:c1:confirm:{$run->id}");
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");
    expect(gateTexts($s))->toHaveCount(1)->and(inWs($s['ws'], fn () => $run->refresh()->status->value))->toBe('resolved');
});

it('confirms after the address when an agent had asked for it before the customer tapped Confirm', function (): void {
    $s = gateShop([]);
    $run = gateOrder($s);
    deliver($s['number'], customerWrites(text: 'السلام عليكم', id: 'wamid.G8'));
    inboxAs([...$s['owner']['headers'], 'Idempotency-Key' => 'a-1'])->postJson('/v1/orders/'.gateRow($s)->id.'/address-request')->assertCreated();
    tapButton($s['number'], "trik:c1:confirm:{$run->id}");
    expect(gateTexts($s))->toHaveCount(1); // asked once

    deliver($s['number'], customerWrites(text: GOOD_ADDRESS, id: 'wamid.G9'));
    expect(gateRow($s)->status->value)->toBe('confirmed')->and(inWs($s['ws'], fn () => $run->refresh()->status->value))->toBe('resolved');
});

it('stops asking to confirm once a call asked for the deposit', function (): void {
    $s = gateShop(['deposit_at' => 30]);
    $run = gateOrder($s, '12 شارع التحرير، الدقي، الجيزة');
    $id = gateRow($s)->id;
    $result = inWs($s['ws'], fn (): string => app(ConfirmOrder::class)->byCall(app(OrderReader::class)->find($id), $s['owner']['user']->id));

    expect($result)->toBe('deposit')->and(inWs($s['ws'], fn () => $run->refresh()))->status->value->toBe('resolved')->outcome->toBe('deposit_requested');
});

it('scores an order nobody scored yet before a yes confirms it', function (): void {
    $s = gateShop(['deposit_at' => 30]);
    gateOrder($s, '12 شارع التحرير، الدقي، الجيزة');
    inWs($s['ws'], fn () => DB::table('orders_orders')->update(['risk_score' => null, 'risk_action' => null])); // the score's job hasn't run
    $id = gateRow($s)->id;

    expect(inWs($s['ws'], fn (): string => app(ConfirmOrder::class)->byCustomer($id, 'ai_agent')))->toBe('deposit');
});
