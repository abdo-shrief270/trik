<?php

declare(strict_types=1);

use App\Support\Billing\BillingGate;
use App\Support\Contacts\BlockedNumbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Confirmation\Application\Jobs\AdvanceRun;
use Modules\Confirmation\Application\Jobs\HandleAddressReply;
use Modules\Confirmation\Application\Jobs\HandleOrderCode;
use Modules\Confirmation\Application\ShopperCodes;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderEvent;
use Modules\WhatsApp\Application\DisconnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Direction;
use Modules\WhatsApp\Infrastructure\Models\Message;

require_once dirname(__DIR__).'/StorePagesHelpers.php';

/** What the shopper's phone sends when they tap the link: the text it carries. */
function linkText(string $url): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    return (string) $q['text'];
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    config(['trik.features.commerce' => 'all', 'trik.features.commerce_woocommerce' => 'all', 'trik.features.store_pages' => 'all', 'trik.features.risk' => 'none']);
    $shop = confirmationWorkspace('Beit El Otn');
    [$this->owner, $this->ws, $this->number] = [$shop['owner'], $shop['ws'], $shop['number']];
    inWs($this->ws, fn () => $this->number->forceFill(['display_phone_number' => '+20 11 0000 0001'])->save());
    [$this->store, $this->key] = pagesStore($this->ws);
    $this->link = fn (string $order = '1041', string $language = 'ar'): string => storePages($this->key, 'GET', "shopper/confirm-link?order={$order}&number={$order}&language={$language}")->assertOk()->json('data.url');
    $this->status = fn (string $order): string => inWs($this->ws, fn () => Order::query()->findOrFail($order)->status->value);
});

it("confirms the order at once with the message from the shop's thank-you page", function (): void {
    $order = storeOrder($this->ws, $this->store, '1041');
    $url = ($this->link)();
    expect($url)->toStartWith('https://wa.me/201100000001?text=')
        ->and(linkText($url))->toMatch('/^أكّد طلبي #1041\n\nref: [0-9a-z]{10}$/u');

    deliver($this->number, customerWrites(text: linkText($url), id: 'wamid.L1'));
    expect(($this->status)($order))->toBe('confirmed');
    inWs($this->ws, function () use ($order): void {
        $said = OrderEvent::query()->where('order_id', $order)->where('type', 'confirmation_reply')->sole();
        expect($said->data)->toEqual(['action' => 'confirm', 'via' => 'thank_you_page'])
            ->and(ConfirmationRun::query()->where('order_id', $order)->sole()->outcome)->toBe('confirmed')
            ->and(OrderEvent::query()->where('order_id', $order)->where('type', 'confirmation_escalated')->exists())->toBeFalse() // it isn't "the customer wrote"
            ->and(Message::query()->where('type', 'text')->where('direction', Direction::Outbound)->count())->toBe(1); // the thanks
    });
    storePages($this->key, 'POST', 'orders/lookup', ['external_ids' => ['1041']])->assertJsonPath('data.0.confirmation.state', 'confirmed')->assertJsonPath('data.0.confirmation.by', 'customer');
});

it('works once', function (): void {
    $order = storeOrder($this->ws, $this->store, '1041');
    $text = linkText(($this->link)());
    deliver($this->number, customerWrites(text: $text, id: 'wamid.L1'));
    // the order is open again (a change the team is asked for): the same message is no yes to what it says now
    inWs($this->ws, fn () => Order::query()->whereKey($order)->update(['status' => 'confirming', 'confirmed_at' => null]));
    deliver($this->number, customerWrites(text: $text, id: 'wamid.L2'));
    expect(($this->status)($order))->toBe('confirming')
        ->and(($this->link)())->not->toContain(substr($text, -10)); // a new link has a new code
});

it('gives the same link while it is good, and another for another order', function (): void {
    expect(($this->link)())->toBe(($this->link)())->and(($this->link)())->not->toBe(($this->link)('1042'))
        ->and(inWs($this->ws, fn () => DB::table('confirmation_order_codes')->count()))->toBe(2);
});

it('never says whether an order exists', function (): void {
    storeOrder($this->ws, $this->store, '1041');
    $strip = fn (string $url): string => substr($url, 0, -10); // without the code
    $real = storePages($this->key, 'GET', 'shopper/confirm-link?order=1041')->assertOk();
    $none = storePages($this->key, 'GET', 'shopper/confirm-link?order=9999')->assertOk();
    expect(array_keys($real->json('data')))->toBe(['url', 'expires_at'])->and(array_keys($none->json('data')))->toBe(['url', 'expires_at'])
        ->and($strip($real->json('data.url')))->toBe($strip($none->json('data.url')))
        ->and(urldecode($real->getContent()))->not->toContain('Mona')->not->toContain('1012345678');
});

it("counts for nothing from another phone, with other words, for another number's link, or too late", function (): void {
    $order = storeOrder($this->ws, $this->store, '1041');
    $text = linkText(($this->link)());
    deliver($this->number, customerWrites(from: '201055555555', text: $text, id: 'wamid.1'));
    expect(($this->status)($order))->toBe('confirming');

    deliver($this->number, customerWrites(text: str_replace('أكّد طلبي', 'الغي طلبي', $text), id: 'wamid.2')); // they changed it: a person reads it
    expect(($this->status)($order))->toBe('confirming');

    deliver($this->number, customerWrites(text: 'ref: 0000000000', id: 'wamid.3')); // a guess
    expect(($this->status)($order))->toBe('confirming');

    $this->travel(121)->minutes();
    deliver($this->number, customerWrites(text: $text, id: 'wamid.4'));
    expect(($this->status)($order))->not->toBe('confirmed');
});

it("is the store's own: the same order id in another shop is another order", function (): void {
    $stranger = confirmationWorkspace('Other shop', pnid: 'PNID-2');
    [$theirs] = pagesStore($stranger['ws'], 'stranger.example');
    $victim = storeOrder($stranger['ws'], $theirs, '1041');
    [$second] = pagesStore($this->ws, 'second.example');
    $sibling = storeOrder($this->ws, $second, '1041');

    $text = linkText(($this->link)()); // our store has no such order
    deliver($stranger['number'], customerWrites(text: $text, id: 'wamid.X', pnid: 'PNID-2'));
    deliver($this->number, customerWrites(text: $text, id: 'wamid.Y'));
    expect(inWs($stranger['ws'], fn () => Order::query()->findOrFail($victim)->status->value))->toBe('confirming')
        ->and(($this->status)($sibling))->toBe('confirming');
});

it('waits for an order the store has not sent yet', function (): void {
    $text = linkText(($this->link)());
    $code = substr($text, -10);
    $codes = fn (): string => inWs($this->ws, fn (): string => app(ShopperCodes::class)->confirm($code, ShopperCodes::fingerprint($text), '201012345678', $this->number->id, time()));
    expect($codes())->toBe('no_order');
    $order = storeOrder($this->ws, $this->store, '1041');
    expect($codes())->toBe('done')->and(($this->status)($order))->toBe('confirmed')->and($codes())->toBe('ignored');

    $job = (new HandleOrderCode('0000000000', str_repeat('0', 64), '201012345678', $this->number->id, time()))->withFakeQueueInteractions();
    inWs($this->ws, fn () => $job->handle(app(ShopperCodes::class)));
    $job->assertNotReleased();
});

it('keeps the checks of a yes: a held order goes to a person', function (): void {
    $order = storeOrder($this->ws, $this->store, '1041');
    inWs($this->ws, fn () => Order::query()->whereKey($order)->update(['held_at' => now(), 'hold_reason' => 'duplicate']));
    deliver($this->number, customerWrites(text: linkText(($this->link)()), id: 'wamid.1'));
    expect(($this->status)($order))->toBe('confirming')
        ->and(inWs($this->ws, fn () => Order::query()->findOrFail($order)->needs_call_at))->not->toBeNull();
});

it('confirms where Trik does not send the message itself, and leaves a paid order alone', function (): void {
    inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['enabled' => false])->assertOk();
    $order = storeOrder($this->ws, $this->store, '1041');
    $paid = storeOrder($this->ws, $this->store, '1042', payment: 'prepaid');
    deliver($this->number, customerWrites(text: linkText(($this->link)('1041', 'en')), id: 'wamid.1'));
    deliver($this->number, customerWrites(text: linkText(($this->link)('1042')), id: 'wamid.2'));
    expect(($this->status)($order))->toBe('confirmed')->and(($this->status)($paid))->toBe('new');
});

it('needs a connected number, an order id, and stops a script', function (): void {
    storePages($this->key, 'GET', 'shopper/confirm-link')->assertUnprocessable();
    storePages($this->key, 'GET', 'shopper/confirm-link?order='.urlencode('1 or 1'))->assertUnprocessable();
    storePages($this->key, 'GET', 'shopper/confirm-link?order=1&number='.urlencode("1\nhttps://evil.example"))->assertUnprocessable();
    foreach (range(1, 20) as $i) {
        storePages($this->key, 'GET', 'shopper/confirm-link?order=7')->assertOk();
    }
    storePages($this->key, 'GET', 'shopper/confirm-link?order=7')->assertStatus(429);
    inWs($this->ws, fn () => app(DisconnectNumber::class)->handle($this->number->id));
    storePages($this->key, 'GET', 'shopper/confirm-link?order=8')->assertStatus(409)->assertJsonPath('code', 'whatsapp-not-connected');
});

it('is not read as the address or the change an earlier order of theirs waits for', function (): void {
    inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['address_capture' => true])->assertOk();
    $vague = storeOrder($this->ws, $this->store, '1040');
    inWs($this->ws, fn () => Order::query()->whereKey($vague)->update(['address_needs_fix' => true]));
    tapButton($this->number, 'trik:c1:confirm:'.inWs($this->ws, fn () => ConfirmationRun::query()->where('order_id', $vague)->sole()->id));
    $order = storeOrder($this->ws, $this->store, '1041');
    $text = linkText(($this->link)());

    Queue::fake([SendOutgoingMessage::class, HandleAddressReply::class]);
    deliver($this->number, customerWrites(text: $text, id: 'wamid.1'));
    expect(($this->status)($order))->toBe('confirmed');
    Queue::assertNotPushed(HandleAddressReply::class);
    deliver($this->number, customerWrites(text: '12 شارع التحرير، الدقي', id: 'wamid.2')); // their address still is
    Queue::assertPushed(HandleAddressReply::class, 1);
});

it('does not get round the plan limit or the block list: a person takes the order', function (string $why): void {
    $why === 'plan'
        ? $this->mock(BillingGate::class, fn ($m) => $m->shouldIgnoreMissing()->shouldReceive('confirmationBlocked')->andReturn(true))
        : $this->mock(BlockedNumbers::class, fn ($m) => $m->shouldIgnoreMissing()->shouldReceive('isBlocked')->andReturn(true));
    $order = storeOrder($this->ws, $this->store, '1041');
    deliver($this->number, customerWrites(text: linkText(($this->link)()), id: 'wamid.1'));
    expect(($this->status)($order))->not->toBe('confirmed');
    inWs($this->ws, function () use ($order): void {
        expect(Order::query()->findOrFail($order)->needs_call_reason)->toBe('customer_replied')
            ->and(OrderEvent::query()->where('order_id', $order)->where('type', 'confirmation_reply')->exists())->toBeTrue()
            ->and(Message::query()->where('direction', Direction::Outbound)->exists())->toBeFalse();
    });
})->with(['plan', 'block']);

it('does not outrun the duplicate check of an order that arrived a moment ago', function (): void {
    config(['trik.features.order_checks' => 'all']);
    inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['checks' => ['enabled' => true, 'duplicate_action' => 'hold']])->assertOk();
    storeOrder($this->ws, $this->store, '1040');
    Queue::fake([SendOutgoingMessage::class, AdvanceRun::class]); // the run's first step is still in the queue
    $second = storeOrder($this->ws, $this->store, '1041');
    deliver($this->number, customerWrites(text: linkText(($this->link)()), id: 'wamid.1'));
    expect(($this->status)($second))->not->toBe('confirmed')
        ->and(inWs($this->ws, fn () => Order::query()->findOrFail($second)->hold_reason))->toBe('duplicate');
});

it('does nothing to a message where the pages are off', function (): void {
    $order = storeOrder($this->ws, $this->store, '1041');
    $text = linkText(($this->link)());
    config(['trik.features.store_pages' => 'none']);
    Queue::fake([SendOutgoingMessage::class, HandleOrderCode::class]);
    $asked = 0;
    DB::listen(function ($q) use (&$asked): void {
        $asked += (int) str_contains($q->sql, 'confirmation_order_codes');
    });
    deliver($this->number, customerWrites(text: $text, id: 'wamid.1'));
    Queue::assertNotPushed(HandleOrderCode::class);
    expect($asked)->toBe(0)->and(($this->status)($order))->toBe('confirming');
});

it("has its own count per address: the shop's own server asks for every shopper", function (): void {
    config(['store_pages.address_requests_per_minute' => 2, 'store_pages.shopper_links_per_minute' => 4]);
    foreach (range(1, 4) as $i) {
        storePages($this->key, 'GET', "shopper/confirm-link?order={$i}")->assertOk();
    }
    storePages($this->key, 'GET', 'shopper/confirm-link?order=5')->assertStatus(429);
    storePages($this->key, 'GET', 'summary')->assertOk(); // the team's page still opens
});
