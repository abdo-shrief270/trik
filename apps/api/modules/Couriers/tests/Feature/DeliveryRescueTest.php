<?php

declare(strict_types=1);

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Realtime\Realtime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Couriers\Application\CouriersPersonalData;
use Modules\Couriers\Application\Rescues;
use Modules\Couriers\Domain\RescueAnswer;
use Modules\Couriers\Domain\RescueStatus;
use Modules\Couriers\Infrastructure\Models\Account;
use Modules\Couriers\Infrastructure\Models\Rescue;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Couriers\Infrastructure\Providers\FakeCourier;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderEvent;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

require_once __DIR__.'/../CouriersHelpers.php';

/*
 * Delivery rescue (#196): a failed attempt → the customer picks another day or fixes the address on WhatsApp, and the
 * answer goes back to the courier through the provider interface.
 */
beforeEach(function (): void {
    config(['trik.couriers.fake.enabled' => true, 'trik.features.couriers' => 'all',
        'campaigns.quiet_hours' => '22:00-09:00', 'campaigns.timezone' => 'Africa/Cairo']);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Africa/Cairo'));
    Queue::fake([SendOutgoingMessage::class]);
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->owner = ownerWithWorkspace('Rescue Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    deliver($this->number, customerWrites()); // the window is open
    $res = cpConnect($this->owner['headers']);
    [$this->account, $this->secret] = [$res->json('data.id'), $res->json('data.webhook_secret')];
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['rescue' => ['enabled' => true, 'days' => 2]])->assertOk()
        ->assertJsonPath('data.rescue', ['enabled' => true, 'template_name' => null, 'days' => 2]);
    $this->order = cpOrder($this->ws, 'DR-1');
    $this->tracking = cpBook($this->owner['headers'], $this->order->id)->json('data.tracking_number');
});

function lastOut(): Message
{
    return Message::query()->where('direction', 'out')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
}

/** @return array<string, string> payload => title */
function buttonsOf(Message $m): array
{
    return collect($m->body['interactive']['action']['buttons'] ?? [])->mapWithKeys(fn (array $b): array => [$b['reply']['id'] => $b['reply']['title']])->all();
}

it('asks after a failed attempt, and books the day the customer picks with the courier', function (): void {
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED', 'f1')])->assertOk();

    $rescue = inWs($this->ws, fn () => Rescue::query()->sole());
    $ask = inWs($this->ws, fn () => lastOut());
    $buttons = inWs($this->ws, fn () => buttonsOf($ask));
    expect($rescue->status->value)->toBe('sent')->and($rescue->channel)->toBe('session')->and($rescue->attempt)->toBe(1)
        ->and($ask->body['interactive']['body']['text'])->toContain('#DR-1')
        ->and(array_keys($buttons))->toBe([RescueAnswer::payload('tomorrow', $rescue->id), RescueAnswer::payload('later', $rescue->id), RescueAnswer::payload('addr', $rescue->id)]);

    // a redelivered event starts nothing new
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED', 'f1')])->assertOk();
    expect(inWs($this->ws, fn () => Rescue::query()->count()))->toBe(1);

    // "another day": the next days as buttons (Western digits), then the day
    tapButton($this->number, RescueAnswer::payload('later', $rescue->id));
    $days = inWs($this->ws, fn () => buttonsOf(lastOut()));
    expect($days)->toHaveCount(2)->and(array_values($days)[0])->toBe('الخميس 17/12')
        ->and(array_keys($days)[0])->toBe(RescueAnswer::payload('d20261217', $rescue->id));

    tapButton($this->number, RescueAnswer::payload('d20261217', $rescue->id));
    $done = inWs($this->ws, fn () => Rescue::query()->sole());
    expect($done->status->value)->toBe('rescheduled')->and($done->chosen_date?->toDateString())->toBe('2026-12-17')->and($done->courier_result)->toBe('ok')
        ->and(FakeCourier::calls($this->tracking))->toBe([['reschedule', '2026-12-17']])
        ->and(inWs($this->ws, fn () => lastOut()->body['text']['body']))->toContain('17/12');
    expect(inWs($this->ws, fn () => OrderEvent::query()->where('order_id', $this->order->id)->pluck('type')->all()))
        ->toContain('delivery_rescue_sent', 'delivery_rescheduled');

    // answered once: a second tap changes nothing; and a forged or past day is ignored on a fresh rescue
    tapButton($this->number, RescueAnswer::payload('tomorrow', $rescue->id));
    expect(FakeCourier::calls($this->tracking))->toHaveCount(1);
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$this->order->id}/shipment")->assertOk()
        ->assertJsonPath('data.rescues.0.status', 'rescheduled')->assertJsonPath('data.rescues.0.chosen_date', '2026-12-17');
});

it('ignores a button from another number and a day out of range', function (): void {
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED')])->assertOk();
    $rescue = inWs($this->ws, fn () => Rescue::query()->sole());
    deliver($this->number, customerWrites(from: '201099999999', id: 'wamid.X'));
    tapButton($this->number, RescueAnswer::payload('tomorrow', $rescue->id), '201099999999');
    tapButton($this->number, RescueAnswer::payload('d20261215', $rescue->id)); // today
    tapButton($this->number, RescueAnswer::payload('d20270101', $rescue->id)); // too far
    expect(inWs($this->ws, fn () => Rescue::query()->sole()->status->value))->toBe('sent')->and(FakeCourier::calls($this->tracking))->toBe([]);
});

it('keeps the newest answer when WhatsApp delivers an older button after it', function (): void {
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED')])->assertOk();
    $rescue = inWs($this->ws, fn () => Rescue::query()->sole());
    $tap = fn (string $choice, int $at) => deliver($this->number, CloudApi::wrap('PNID-1', ['messages' => [['from' => '201012345678', 'id' => "wamid.{$choice}{$at}",
        'timestamp' => (string) (now()->getTimestamp() + $at), 'type' => 'button', 'button' => ['text' => 'x', 'payload' => RescueAnswer::payload($choice, $rescue->id)]]]]));
    $tap('addr', -5);
    $tap('tomorrow', -30); // pressed before "another address"
    expect(inWs($this->ws, fn () => Rescue::query()->sole()->status->value))->toBe('awaiting_address')
        ->and(FakeCourier::calls($this->tracking))->toBe([]);
    $tap('tomorrow', 0); // pressed after it
    expect(inWs($this->ws, fn () => Rescue::query()->sole()->status->value))->toBe('rescheduled');
});

it('takes the corrected address from the chat, puts it on the order and sends it to the courier', function (): void {
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED')])->assertOk();
    $rescue = inWs($this->ws, fn () => Rescue::query()->sole());
    tapButton($this->number, RescueAnswer::payload('addr', $rescue->id));
    expect(inWs($this->ws, fn () => Rescue::query()->sole()->status->value))->toBe('awaiting_address')
        ->and(inWs($this->ws, fn () => lastOut()->body['text']['body']))->toContain('#DR-1');

    deliver($this->number, customerWrites(text: 'الجيزة، الدقي، 15 شارع مصدق، عمارة 4 الدور 3 شقة 12', id: 'wamid.ADDR'));

    $done = inWs($this->ws, fn () => Rescue::query()->sole());
    expect($done->status->value)->toBe('address_updated')->and($done->address_text)->toContain('شارع مصدق')
        ->and(array_column(FakeCourier::calls($this->tracking), 0))->toBe(['address'])
        ->and(inWs($this->ws, fn () => Order::query()->find($this->order->id)->address['street'] ?? null))->toContain('مصدق');
    // the next message from the customer is a normal chat message again
    deliver($this->number, customerWrites(text: 'شكرا', id: 'wamid.THX'));
    expect(FakeCourier::calls($this->tracking))->toHaveCount(1);
});

it('routes an address reply to the rescue it quotes when the customer has two waiting, else to the newest', function (): void {
    // two parcels for the same customer, both failed, and both waiting for an address
    $second = cpOrder($this->ws, 'DR-2');
    $secondTracking = cpBook($this->owner['headers'], $second->id)->json('data.tracking_number');
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED')])->assertOk();
    $this->travel(1)->minutes();
    cpWebhook($this->account, $this->secret, [cpEvent($secondTracking, 'DELIVERY_FAILED')])->assertOk();
    [$first, $newest] = inWs($this->ws, fn () => [Rescue::query()->where('order_id', $this->order->id)->sole(), Rescue::query()->where('order_id', $second->id)->sole()]);
    tapButton($this->number, RescueAnswer::payload('addr', $first->id));
    tapButton($this->number, RescueAnswer::payload('addr', $newest->id));
    $first = inWs($this->ws, fn () => Rescue::query()->findOrFail($first->id));
    expect($first->status)->toBe(RescueStatus::AwaitingAddress)->and($first->address_prompt_id)->not->toBeNull()
        ->and(inWs($this->ws, fn () => Rescue::query()->findOrFail($newest->id)->status))->toBe(RescueStatus::AwaitingAddress);

    // unquoted: the newest rescue takes it
    $address = 'الجيزة، الدقي، 15 شارع مصدق، عمارة 4 الدور 3 شقة 12';
    deliver($this->number, customerWrites(text: $address, id: 'wamid.PLAIN'));
    expect(inWs($this->ws, fn () => Rescue::query()->findOrFail($newest->id)->status))->toBe(RescueStatus::AddressUpdated)
        ->and(inWs($this->ws, fn () => Rescue::query()->findOrFail($first->id)->status))->toBe(RescueStatus::AwaitingAddress)
        ->and(array_column(FakeCourier::calls($secondTracking), 0))->toBe(['address'])->and(FakeCourier::calls($this->tracking))->toBe([]);

    // a third parcel waits too; the customer quotes the first rescue's request for the address: the first one takes it
    $third = cpOrder($this->ws, 'DR-3');
    $thirdTracking = cpBook($this->owner['headers'], $third->id)->json('data.tracking_number');
    $this->travel(1)->minutes();
    cpWebhook($this->account, $this->secret, [cpEvent($thirdTracking, 'DELIVERY_FAILED')])->assertOk();
    $latest = inWs($this->ws, fn () => Rescue::query()->where('order_id', $third->id)->sole());
    tapButton($this->number, RescueAnswer::payload('addr', $latest->id));
    inWs($this->ws, fn () => Message::query()->whereKey($first->address_prompt_id)->update(['provider_message_id' => 'wamid.ASK-FIRST']));
    deliver($this->number, CloudApi::wrap('PNID-1', [
        'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => '201012345678']],
        'messages' => [['from' => '201012345678', 'id' => 'wamid.QUOTED', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text',
            'text' => ['body' => 'الجيزة، الدقي، 20 شارع التحرير، عمارة 7 الدور 2 شقة 5'], 'context' => ['from' => 'PNID-1', 'id' => 'wamid.ASK-FIRST']]],
    ]));
    expect(inWs($this->ws, fn () => Rescue::query()->findOrFail($first->id)->status))->toBe(RescueStatus::AddressUpdated)
        ->and(inWs($this->ws, fn () => Rescue::query()->findOrFail($first->id)->address_text))->toContain('20 شارع التحرير')
        ->and(inWs($this->ws, fn () => Rescue::query()->findOrFail($latest->id)->status))->toBe(RescueStatus::AwaitingAddress)
        ->and(array_column(FakeCourier::calls($this->tracking), 0))->toBe(['address'])->and(FakeCourier::calls($thirdTracking))->toBe([]);

    // a quote of a message that is no rescue's (or another workspace's): the newest waiting one, as unquoted
    deliver($this->number, CloudApi::wrap('PNID-1', [
        'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => '201012345678']],
        'messages' => [['from' => '201012345678', 'id' => 'wamid.QUOTED-2', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text',
            'text' => ['body' => $address], 'context' => ['from' => 'PNID-1', 'id' => 'wamid.SOMETHING-ELSE']]],
    ]));
    expect(inWs($this->ws, fn () => Rescue::query()->findOrFail($latest->id)->status))->toBe(RescueStatus::AddressUpdated);
});

it('hands the rescue to the team when the address is unclear or the courier refuses', function (): void {
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED')])->assertOk();
    $rescue = inWs($this->ws, fn () => Rescue::query()->sole());
    tapButton($this->number, RescueAnswer::payload('addr', $rescue->id));
    deliver($this->number, customerWrites(text: 'عند المسجد', id: 'wamid.VAGUE'));
    expect(inWs($this->ws, fn () => Rescue::query()->sole()->only(['status', 'courier_result'])))->toEqual(['status' => RescueStatus::NeedsAgent, 'courier_result' => 'address_unclear'])
        ->and(collect($this->realtime->sent)->where('data.type', 'delivery_rescue.needs_agent')->where('data.reason', 'address_unclear'))->not->toBeEmpty();

    // the second attempt fails too; the courier is down when the customer picks tomorrow
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'OUT_FOR_DELIVERY'), cpEvent($this->tracking, 'DELIVERY_FAILED', null, now()->addMinute()->toIso8601String())])->assertOk();
    $second = inWs($this->ws, fn () => Rescue::query()->where('attempt', 2)->sole());
    inWs($this->ws, fn () => Account::query()->findOrFail($this->account)->forceFill(['credentials' => ['api_key' => 'fail-now']])->save());
    tapButton($this->number, RescueAnswer::payload('tomorrow', $second->id));
    expect(inWs($this->ws, fn () => Rescue::query()->find($second->id)->only(['status', 'courier_result'])))
        ->toEqual(['status' => RescueStatus::NeedsAgent, 'courier_result' => 'courier-unavailable']);
});

it('waits for the end of quiet hours, respects a STOP, skips with the window closed and no template, and expires', function (): void {
    // 23:00 Cairo: quiet; the tick sends it at 09:00
    $this->travelTo(CarbonImmutable::parse('2026-12-15 23:00', 'Africa/Cairo'));
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED')])->assertOk();
    $rescue = inWs($this->ws, fn () => Rescue::query()->sole());
    expect($rescue->status->value)->toBe('scheduled')->and($rescue->due_at?->toIso8601String())->toBe(CarbonImmutable::parse('2026-12-16 09:00', 'Africa/Cairo')->utc()->toIso8601String());
    $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));
    deliver($this->number, customerWrites(id: 'wamid.MORNING')); // still talking: the window is open
    // (couriers:tick finds it on the owner connection and queues SendRescue: TickTest covers the query)
    inWs($this->ws, fn () => app(Rescues::class)->send($rescue->id));
    expect(inWs($this->ws, fn () => Rescue::query()->sole()->status->value))->toBe('sent');

    // nobody answers: it expires after COURIERS_RESCUE_ANSWER_HOURS
    inWs($this->ws, fn () => app(Rescues::class)->expire($rescue->id)); // too early: nothing
    expect(inWs($this->ws, fn () => Rescue::query()->sole()->status->value))->toBe('sent');
    $this->travel(13)->hours();
    inWs($this->ws, fn () => app(Rescues::class)->expire($rescue->id));
    expect(inWs($this->ws, fn () => Rescue::query()->sole()->status->value))->toBe('expired');

    // a STOP: no rescue message (utility consent)
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:00', 'Africa/Cairo'));
    deliver($this->number, customerWrites(id: 'wamid.NOON'));
    $o2 = cpOrder($this->ws, 'DR-2');
    $t2 = cpBook($this->owner['headers'], $o2->id)->json('data.tracking_number');
    inWs($this->ws, fn () => app(ContactConsents::class)->revoke($o2->contact_id, ConsentPurpose::Utility, ConsentSource::StopWord, null));
    cpWebhook($this->account, $this->secret, [cpEvent($t2, 'DELIVERY_FAILED')])->assertOk();
    expect(inWs($this->ws, fn () => Rescue::query()->where('order_id', $o2->id)->sole()->only(['status', 'reason'])))
        ->toEqual(['status' => RescueStatus::Skipped, 'reason' => 'opted_out']);

    // the window closed and no template set
    $o3 = cpOrder($this->ws, 'DR-3', phone: '01055556666'); // a customer who never wrote
    $t3 = cpBook($this->owner['headers'], $o3->id)->json('data.tracking_number');
    cpWebhook($this->account, $this->secret, [cpEvent($t3, 'DELIVERY_FAILED')])->assertOk();
    expect(inWs($this->ws, fn () => Rescue::query()->where('order_id', $o3->id)->sole()->reason))->toBe('window_closed');
});

it('does nothing when the seller left it off or the flag is off, and closes when the parcel is delivered', function (): void {
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['rescue' => ['enabled' => false]])->assertOk();
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED', 'a')])->assertOk();
    expect(inWs($this->ws, fn () => Rescue::query()->count()))->toBe(0);

    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['rescue' => ['enabled' => true]])->assertOk();
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'OUT_FOR_DELIVERY', 'b'), cpEvent($this->tracking, 'DELIVERY_FAILED', 'c', now()->addMinute()->toIso8601String())])->assertOk();
    expect(inWs($this->ws, fn () => Rescue::query()->sole()->status->value))->toBe('sent');
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERED', 'd', now()->addMinutes(2)->toIso8601String())])->assertOk();
    expect(inWs($this->ws, fn () => Rescue::query()->sole()->only(['status', 'reason'])))->toEqual(['status' => RescueStatus::Closed, 'reason' => 'delivered']);

    // the Rescues service itself stays quiet without the flag
    config(['trik.features.couriers' => 'none']);
    $o2 = cpOrder($this->ws, 'DR-9');
    $shipment = inWs($this->ws, fn () => Shipment::query()->create(['order_id' => $o2->id, 'provider' => 'fake', 'tracking_number' => 'FAKE-OFF']));
    inWs($this->ws, fn () => app(Rescues::class)->start($shipment->id, 1));
    expect(inWs($this->ws, fn () => Rescue::query()->where('order_id', $o2->id)->count()))->toBe(0);
});

it('counts one failed attempt once when the courier reports it again under another event id (review of #577)', function (): void {
    $at = now()->toIso8601String();
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED', 'hook-1', $at)])->assertOk();
    // the same attempt again (a poll's or a redelivery's own id): no second attempt, no second message to the customer
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED', 'poll-1', $at)])->assertOk();
    expect(inWs($this->ws, fn () => Rescue::query()->count()))->toBe(1)
        ->and(inWs($this->ws, fn () => Shipment::query()->where('tracking_number', $this->tracking)->sole()->attempts))->toBe(1);

    // the next day's attempt fails without an "out for delivery" in between: a new attempt
    $this->travel(20)->hours();
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED', 'hook-2')])->assertOk();
    expect(inWs($this->ws, fn () => Shipment::query()->where('tracking_number', $this->tracking)->sole()->attempts))->toBe(2)
        ->and(inWs($this->ws, fn () => Rescue::query()->where('attempt', 2)->count()))->toBe(1);
});

it('never asks the customer of a cancelled order when to deliver it', function (): void {
    // cancelled before the courier's failed attempt: no rescue at all
    inWs($this->ws, fn () => Order::query()->whereKey($this->order->id)->update(['status' => 'cancelled', 'cancelled_at' => now()]));
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED', 'c1')])->assertOk();
    expect(inWs($this->ws, fn () => Rescue::query()->count()))->toBe(0);

    // cancelled while the rescue waited for the end of quiet hours: closed, nothing sent
    inWs($this->ws, fn () => Order::query()->whereKey($this->order->id)->update(['status' => 'shipped', 'cancelled_at' => null]));
    $this->travelTo(CarbonImmutable::parse('2026-12-16 23:00', 'Africa/Cairo'));
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED', 'c2')])->assertOk();
    $rescue = inWs($this->ws, fn () => Rescue::query()->sole());
    expect($rescue->status)->toBe(RescueStatus::Scheduled);
    inWs($this->ws, fn () => Order::query()->whereKey($this->order->id)->update(['status' => 'cancelled', 'cancelled_at' => now()]));
    $this->travelTo(CarbonImmutable::parse('2026-12-17 09:01', 'Africa/Cairo'));
    inWs($this->ws, fn () => app(Rescues::class)->send($rescue->id));
    $rescue = inWs($this->ws, fn () => Rescue::query()->sole());
    expect($rescue->status)->toBe(RescueStatus::Closed)->and($rescue->reason)->toBe('order_cancelled')->and($rescue->message_id)->toBeNull();
});

it('exports and erases what a rescue keeps about the customer (privacy requests, review of #577)', function (): void {
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED')])->assertOk();
    $rescue = inWs($this->ws, fn () => Rescue::query()->sole());
    tapButton($this->number, RescueAnswer::payload('addr', $rescue->id));
    deliver($this->number, customerWrites(text: 'عند المسجد', id: 'wamid.PRIV'));
    $phone = inWs($this->ws, fn () => Rescue::query()->sole()->customer_phone);
    expect(array_map(fn (object $s): string => $s::class, app(PersonalDataRegistry::class)->sources()))->toContain(CouriersPersonalData::class);

    $export = inWs($this->ws, fn () => app(CouriersPersonalData::class)->export(new DataSubject(phones: [$phone])));
    expect($export['rescues'])->toHaveCount(1)->and($export['rescues'][0]['address_text'])->toContain('المسجد')->and($export['returns'])->toBe([]);
    expect(inWs($this->ws, fn () => app(CouriersPersonalData::class)->redact(new DataSubject(phones: [$phone]))))->toBe(1);
    $erased = inWs($this->ws, fn () => Rescue::query()->sole());
    expect($erased->customer_phone)->toBe('')->and($erased->address_text)->toBeNull();
});

it('leaves the "needs you" list once a person gave the courier the day or the address', function (): void {
    $status = fn (string $id): array => inWs($this->ws, fn () => Rescue::query()->findOrFail($id)->only(['status', 'reason', 'courier_result']));
    $stuck = function (string $order, string $tracking): string {
        cpWebhook($this->account, $this->secret, [cpEvent($tracking, 'DELIVERY_FAILED')])->assertOk();
        $rescue = inWs($this->ws, fn () => Rescue::query()->where('order_id', $order)->sole());
        inWs($this->ws, fn () => Rescue::query()->whereKey($rescue->id)->update(['status' => RescueStatus::NeedsAgent, 'courier_result' => 'address_unclear']));

        return $rescue->id;
    };
    $h = $this->owner['headers'];
    $a = $stuck($this->order->id, $this->tracking);
    $day = now()->addDays(2)->toDateString();
    inboxAs($h)->postJson("/v1/orders/{$this->order->id}/shipment/reschedule", ['date' => $day])->assertOk();
    expect($status($a))->toEqual(['status' => RescueStatus::Rescheduled, 'reason' => 'by_hand', 'courier_result' => 'ok'])
        ->and(inWs($this->ws, fn () => Rescue::query()->findOrFail($a)->chosen_date?->toDateString()))->toBe($day);

    $second = cpOrder($this->ws, 'BH-2');
    $b = $stuck($second->id, cpBook($h, $second->id)->json('data.tracking_number'));
    inboxAs($h)->getJson('/v1/couriers/rescues?status=needs_agent')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $b);
    inboxAs($h)->postJson("/v1/orders/{$second->id}/shipment/address")->assertOk();
    expect($status($b))->toEqual(['status' => RescueStatus::AddressUpdated, 'reason' => 'by_hand', 'courier_result' => 'ok']);
    inboxAs($h)->getJson('/v1/couriers/rescues')->assertOk()->assertJsonCount(0, 'data');

    // the customer was only just asked: their answer still counts
    $third = cpOrder($this->ws, 'BH-3');
    cpWebhook($this->account, $this->secret, [cpEvent(cpBook($h, $third->id)->json('data.tracking_number'), 'DELIVERY_FAILED')])->assertOk();
    inboxAs($h)->postJson("/v1/orders/{$third->id}/shipment/reschedule", ['date' => $day])->assertOk();
    expect(inWs($this->ws, fn () => Rescue::query()->where('order_id', $third->id)->sole()->status))->toBe(RescueStatus::Sent);
});
