<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Couriers\Application\Contracts\InvalidWebhook;
use Modules\Couriers\Application\CustomerUpdates;
use Modules\Couriers\Application\Jobs\SendReviewRequest;
use Modules\Couriers\Domain\MessageStatus;
use Modules\Couriers\Infrastructure\Models\OrderMessage;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Couriers\Infrastructure\Providers\FakeCourier;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderTracking;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderEvent;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Application\LabNumbers;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Modules\Workspaces\Domain\WorkspaceRole;

function shipOrder(string $id = 'SH-1', ?OrderStatus $status = OrderStatus::Confirmed, ?DeliveryStatus $delivery = null, int $daysAgo = 0): OrderInput
{
    return new OrderInput(OrderSource::Shopify, $id, '#'.$id, '01012345678', 'Mona',
        new Address(raw: '12 شارع التحرير الدقي', governorate: Governorate::Giza, area: 'الدقي', street: 'شارع التحرير', building: '12'),
        [new OrderItemInput('فستان', 2, 45000)], now()->subDays($daysAgo), shipping: 5000, status: $status, deliveryStatus: $delivery,
        courier: $delivery === null ? null : 'Bosta', trackingNumber: $delivery === null ? null : 'BOS-1', trackingUrl: $delivery === null ? null : 'https://track.example/BOS-1');
}

/** A signed tracking webhook from the fake courier. */
function courierSays(array $events, ?string $secret = 'courier-secret'): TestResponse
{
    $body = (string) json_encode(['events' => $events]);
    app('auth')->forgetGuards();

    return test()->flushHeaders()->call('POST', '/webhooks/couriers/fake', [], [], [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_COURIER_SIGNATURE' => FakeCourier::sign($body, (string) $secret)], $body);
}

function courierEvent(string $tracking, string $status, string $id): array
{
    return ['id' => $id, 'tracking_number' => $tracking, 'status' => $status, 'at' => now()->toIso8601String()];
}

/** @return list<Message> */
function customerMessages(): array
{
    return array_values(Message::query()->where('direction', 'out')->orderBy('created_at')->orderBy('id')->get()->all());
}

function bookShipment(array $headers, string $order, string $key = 'sh-1'): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => $key])->postJson("/v1/orders/{$order}/shipment", ['provider' => 'fake']);
}

beforeEach(function (): void {
    config(['trik.couriers.fake.enabled' => true, 'trik.couriers.fake.secret' => 'courier-secret']);
    Queue::fake([SendOutgoingMessage::class]);
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    deliver($this->number, customerWrites()); // the window is open
    $this->order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder()));
});

it('books a shipment with the fake courier, once, for confirmed orders only', function (): void {
    $res = bookShipment($this->owner['headers'], $this->order->id)->assertCreated()->assertJsonPath('data.provider', 'fake');
    $tracking = $res->json('data.tracking_number');
    expect($tracking)->toStartWith('FAKE');
    bookShipment($this->owner['headers'], $this->order->id, 'sh-2')->assertOk()->assertJsonPath('data.tracking_number', $tracking);
    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$this->order->id}")->assertOk()
        ->assertJsonPath('data.delivery.courier', 'Fake courier')->assertJsonPath('data.delivery.tracking_number', $tracking)
        ->assertJsonPath('data.delivery.tracking_url', "https://courier.example/track/{$tracking}");

    $pending = inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('SH-2', null)));
    bookShipment($this->owner['headers'], $pending->id, 'sh-3')->assertConflict()->assertJsonPath('code', 'order-not-ready');
    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'sh-4'])->postJson("/v1/orders/{$this->order->id}/shipment", ['provider' => 'bosta'])->assertUnprocessable();

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    bookShipment($agent['headers'], $pending->id, 'sh-5')->assertForbidden();
    inboxAs($agent['headers'])->getJson("/v1/orders/{$this->order->id}/shipment")->assertOk()->assertJsonPath('data.shipment.tracking_number', $tracking);
    $other = ownerWithWorkspace('Other Store');
    bookShipment($other['headers'], $this->order->id, 'sh-6')->assertNotFound();
    inboxAs($other['headers'])->getJson("/v1/orders/{$this->order->id}/shipment")->assertNotFound();

    config(['trik.couriers.fake.enabled' => false]);
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/settings')->assertOk()->assertJsonPath('data.providers', []);
    // another workspace's order stays a 404 even when the courier is unknown (never a hint that the order exists)
    bookShipment($other['headers'], $this->order->id, 'sh-7')->assertNotFound();
    // production: the fake courier's webhook does not exist, even with a valid signature
    courierSays([courierEvent($tracking, 'DELIVERED', 'off-1')])->assertNotFound();
});

it('follows the courier\'s tracking: the order moves, and the customer hears what the seller turned on, once', function (): void {
    $tracking = bookShipment($this->owner['headers'], $this->order->id)->json('data.tracking_number');

    courierSays([courierEvent($tracking, 'PICKED_UP', 'e1'), courierEvent($tracking, 'OUT_FOR_DELIVERY', 'e2')])->assertOk()->assertJson(['accepted' => 2, 'unknown' => 0]);
    courierSays([courierEvent($tracking, 'OUT_FOR_DELIVERY', 'e2')])->assertOk(); // redelivered
    courierSays([courierEvent($tracking, 'LABEL_CREATED', 'e0')])->assertOk(); // changes nothing

    inWs($this->ws, function () use ($tracking): void {
        $order = Order::query()->find($this->order->id);
        $texts = array_map(fn (Message $m): string => $m->body['text']['body'] ?? '', customerMessages());
        expect($order->status->value)->toBe('shipped')
            ->and($order->delivery_status?->value)->toBe('out_for_delivery')
            ->and(Shipment::query()->sole()->status?->value)->toBe('out_for_delivery')
            ->and($texts)->toHaveCount(1) // picked up is off by default; out for delivery once
            ->and($texts[0])->toContain('خرج للتوصيل')->toContain('#SH-1')->toContain("https://courier.example/track/{$tracking}")
            ->and(OrderMessage::query()->sole()->toApi())->toMatchArray(['kind' => 'out_for_delivery', 'status' => 'sent', 'channel' => 'session']);
    });

    courierSays([courierEvent($tracking, 'DELIVERED', 'e3')])->assertOk();
    inWs($this->ws, fn () => expect(Order::query()->find($this->order->id)->status->value)->toBe('delivered')
        ->and(last(customerMessages())->body['text']['body'])->toContain('اتسلّم'));

    inboxAs($this->owner['headers'])->getJson("/v1/orders/{$this->order->id}/shipment")->assertOk()
        ->assertJsonPath('data.delivery_status', 'delivered')
        ->assertJsonPath('data.events.0.status', 'delivered')
        ->assertJsonCount(4, 'data.events')
        ->assertJsonPath('data.messages.1.kind', 'delivered');
    expect(collect($this->realtime->sent)->where('data.type', 'order.updated')->where('data.status', 'delivered'))->not->toBeEmpty();
});

it('links the update to Trik\'s own tracking page when the seller chooses it, and to the courier\'s while the pages are off', function (): void {
    config(['app.frontend_url' => 'https://app.example']);
    $h = $this->owner['headers'];
    inboxAs($h)->getJson('/v1/couriers/settings')->assertOk()->assertJsonPath('data.tracking_link', 'courier');
    inboxAs($h)->putJson('/v1/couriers/settings', ['tracking_link' => 'https://evil.example'])->assertUnprocessable();
    inboxAs($h)->putJson('/v1/couriers/settings', ['tracking_link' => 'trik', 'updates' => ['picked_up' => ['enabled' => true]]])->assertOk()->assertJsonPath('data.tracking_link', 'trik');
    $tracking = bookShipment($h, $this->order->id)->json('data.tracking_number');
    $text = fn (): string => inWs($this->ws, fn (): string => (string) last(customerMessages())->body['text']['body']);

    courierSays([courierEvent($tracking, 'PICKED_UP', 'p1')])->assertOk();
    expect($text())->toContain('https://app.example/track/'.OrderTracking::token($this->order->id, $this->ws))->not->toContain('courier.example');
    config(['trik.features.customer_pages' => 'none']);
    $this->travel(1)->seconds();
    courierSays([courierEvent($tracking, 'OUT_FOR_DELIVERY', 'p2')])->assertOk();
    expect($text())->toContain("https://courier.example/track/{$tracking}")->not->toContain('app.example');
});

it('does not tell the customer of a cancelled order that it was delivered: the timeline records it instead', function (): void {
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['review' => ['enabled' => true]])->assertOk();
    $tracking = bookShipment($this->owner['headers'], $this->order->id)->json('data.tracking_number');
    courierSays([courierEvent($tracking, 'OUT_FOR_DELIVERY', 'c1')])->assertOk();
    $sent = inWs($this->ws, fn () => count(customerMessages()));
    expect($sent)->toBe(1);

    // the customer cancelled at the door, the seller cancelled the order; the courier reports it delivered anyway
    inWs($this->ws, fn () => Order::query()->findOrFail($this->order->id)->forceFill(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()])->save());
    courierSays([courierEvent($tracking, 'DELIVERED', 'c2')])->assertOk();

    inWs($this->ws, function () use ($sent): void {
        $order = Order::query()->findOrFail($this->order->id);
        expect($order->status)->toBe(OrderStatus::Cancelled)
            ->and($order->delivery_status)->toBe(DeliveryStatus::Delivered)
            ->and(customerMessages())->toHaveCount($sent) // no "delivered" message
            ->and(OrderMessage::query()->where('order_id', $order->id)->where('kind', 'delivered')->sole()->only(['status', 'reason']))
            ->toEqual(['status' => MessageStatus::Skipped, 'reason' => 'order_cancelled'])
            ->and(OrderMessage::query()->where('order_id', $order->id)->where('kind', 'review')->exists())->toBeFalse()
            ->and(OrderEvent::query()->where('order_id', $order->id)->where('type', 'delivery_on_cancelled_order')->sole()->data)
            ->toMatchArray(['status' => 'delivered', 'by' => 'courier:fake']);
    });

    // the job queued before a cancellation re-checks the order when it runs
    $other = inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('SH-C2', OrderStatus::Shipped)));
    inWs($this->ws, fn () => Order::query()->findOrFail($other->id)->forceFill(['status' => OrderStatus::Cancelled])->save());
    inWs($this->ws, fn () => app(CustomerUpdates::class)->sendUpdate($other->id, DeliveryStatus::Delivered));
    inWs($this->ws, fn () => expect(OrderMessage::query()->where('order_id', $other->id)->sole()->reason)->toBe('order_cancelled')
        ->and(customerMessages())->toHaveCount($sent));
});

it('refuses unsigned webhooks and bad payloads, and counts unknown parcels', function (): void {
    courierSays([courierEvent('FAKEX', 'DELIVERED', 'e1')], 'wrong')->assertStatus(401)->assertJsonPath('code', 'invalid-signature');
    courierSays([['tracking_number' => 'x']])->assertUnprocessable()->assertJsonPath('code', 'invalid-payload');
    courierSays([courierEvent('FAKE-NOT-OURS', 'DELIVERED', 'e1')])->assertOk()->assertJson(['accepted' => 0, 'unknown' => 1]);
    config(['trik.couriers.fake.enabled' => false]);
    courierSays([courierEvent('FAKEX', 'DELIVERED', 'e1')])->assertNotFound();
});

it('uses the seller\'s template outside the window, skips without one, and still updates a customer who said STOP', function (): void {
    app(FakeWhatsApp::class)->templates['out_for_delivery_v1'] = new Template('out_for_delivery_v1', 'ar', 'approved', 'utility', [['type' => 'BODY', 'text' => '{{1}} {{2}} {{3}}']]);
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['updates' => ['out_for_delivery' => ['template_name' => 'out_for_delivery_v1']]])->assertOk()
        ->assertJsonPath('data.updates.out_for_delivery', ['enabled' => true, 'template_name' => 'out_for_delivery_v1'])
        ->assertJsonPath('data.updates.delivered', ['enabled' => true, 'template_name' => null]);
    $this->travel(25)->hours();
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('SH-9', OrderStatus::Shipped, DeliveryStatus::OutForDelivery)));
    expect($order->delivery_status)->toBe(DeliveryStatus::OutForDelivery);
    // the store moves it on: Shopify's fulfilment said delivered
    inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('SH-9', OrderStatus::Delivered, DeliveryStatus::Delivered)));
    // created already out for delivery (a backfill): no message for that; delivered: no template → skipped
    inWs($this->ws, function () use ($order): void {
        expect(OrderMessage::query()->where('order_id', $order->id)->get()->map(fn ($m) => [$m->kind, $m->status->value, $m->reason])->all())
            ->toBe([['delivered', 'skipped', 'window_closed']]);
    });

    $next = inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('SH-10', OrderStatus::Shipped, DeliveryStatus::InTransit)));
    inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('SH-10', OrderStatus::Shipped, DeliveryStatus::OutForDelivery)));
    inWs($this->ws, function () use ($next): void {
        $sent = OrderMessage::query()->where('order_id', $next->id)->sole();
        $out = Message::query()->findOrFail($sent->message_id);
        expect($sent->channel)->toBe('template')->and($out->body['template']['name'])->toBe('out_for_delivery_v1')
            ->and(collect($out->body['template']['components'][0]['parameters'])->pluck('text')->all())->toBe(['Mona', '#SH-10', 'https://track.example/BOS-1']);
    });

    // a STOP ends broadcasts (marketing and utility), not the updates about the customer's own order (#127)
    $optedOut = inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('SH-11', OrderStatus::Shipped, DeliveryStatus::InTransit)));
    inWs($this->ws, function () use ($optedOut): void {
        foreach (ConsentPurpose::cases() as $purpose) {
            app(ContactConsents::class)->revoke($optedOut->contact_id, $purpose, ConsentSource::StopWord, null);
        }
    });
    inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('SH-11', OrderStatus::Shipped, DeliveryStatus::OutForDelivery)));
    inWs($this->ws, fn () => expect(OrderMessage::query()->where('order_id', $optedOut->id)->where('kind', 'out_for_delivery')->sole()->toApi())
        ->toMatchArray(['status' => 'sent', 'reason' => null]));
});

it('leaves old orders alone and sends nothing for statuses the seller turned off', function (): void {
    $old = inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('OLD', OrderStatus::Shipped, DeliveryStatus::InTransit, daysAgo: 40)));
    inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('OLD', OrderStatus::Delivered, DeliveryStatus::Delivered, daysAgo: 40)));
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['updates' => ['delivered' => ['enabled' => false]]])->assertOk();
    inWs($this->ws, fn () => app(ManageOrder::class)->moveTo(Order::query()->findOrFail($this->order->id), OrderStatus::Shipped, null));
    inWs($this->ws, fn () => app(ManageOrder::class)->moveTo(Order::query()->findOrFail($this->order->id), OrderStatus::Delivered, null));
    inWs($this->ws, fn () => expect(OrderMessage::query()->count())->toBe(0)
        ->and(Order::query()->find($this->order->id)->delivery_status?->value)->toBe('delivered')
        ->and(Order::query()->find($old->id)->delivery_status?->value)->toBe('delivered'));
});

describe('the review request after delivery (#114)', function (): void {
    beforeEach(function (): void {
        inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['review' => ['enabled' => true, 'link' => 'https://g.page/r/mona-store']])->assertOk()
            ->assertJsonPath('data.review', ['enabled' => true, 'delay_hours' => 24, 'template_name' => null, 'link' => 'https://g.page/r/mona-store']);
        $tracking = bookShipment($this->owner['headers'], $this->order->id)->json('data.tracking_number');
        courierSays([courierEvent($tracking, 'DELIVERED', 'd1')])->assertOk();
        $this->review = inWs($this->ws, fn () => OrderMessage::query()->where('kind', 'review')->sole());
    });

    it('asks once, a day later, and sends an unhappy answer to the team', function (): void {
        expect($this->review->status->value)->toBe('scheduled')->and($this->review->due_at->diffInHours(now()->addDay(), true))->toBeLessThan(1);
        inWs($this->ws, function (): void {
            SendReviewRequest::dispatch($this->review->id); // not due yet
        });
        inWs($this->ws, fn () => expect($this->review->refresh()->status->value)->toBe('scheduled'));

        $this->travel(25)->hours();
        deliver($this->number, CloudApi::wrap('PNID-1', ['messages' => [[ // inside the window again (now, after travel)
            'from' => '201012345678', 'id' => 'wamid.W2', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'وصل الحمد لله'],
        ]]]));
        inWs($this->ws, function (): void {
            SendReviewRequest::dispatch($this->review->id);
        });
        inWs($this->ws, function (): void {
            $out = last(customerMessages());
            expect($this->review->refresh()->status->value)->toBe('sent')->and($out->type)->toBe('interactive')
                ->and(collect($out->body['interactive']['action']['buttons'])->pluck('reply.id')->all())
                ->toBe(["trik:r1:good:{$this->review->id}", "trik:r1:okay:{$this->review->id}", "trik:r1:bad:{$this->review->id}"]);
        });

        $tap = fn (string $rating, string $id, string $from = '201012345678') => deliver($this->number, CloudApi::wrap('PNID-1', ['messages' => [[
            'from' => $from, 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => "trik:r1:{$rating}:{$this->review->id}", 'title' => 'x']],
        ]]]));
        $tap('good', 'wamid.X', '201099999999'); // someone else
        inWs($this->ws, fn () => expect($this->review->refresh()->status->value)->toBe('sent'));
        $tap('bad', 'wamid.R1');
        $tap('good', 'wamid.R2'); // a second answer changes nothing
        inWs($this->ws, function (): void {
            expect($this->review->refresh()->status->value)->toBe('answered')->and($this->review->rating?->value)->toBe('bad')
                ->and(last(customerMessages())->body['text']['body'])->toContain('آسفين')->toContain('https://g.page/r/mona-store')
                ->and(DB::table('orders_events')->where('order_id', $this->order->id)->pluck('type')->all())->toContain('review_requested', 'review_answered');
        });
        expect(collect($this->realtime->sent)->firstWhere('data.type', 'review.unhappy')['data'])->toMatchArray(['order_id' => $this->order->id]);
    });

    it('skips it outside the window without a template, and for an order returned meanwhile', function (): void {
        $this->travel(25)->hours();
        inWs($this->ws, function (): void {
            SendReviewRequest::dispatch($this->review->id);
        });
        inWs($this->ws, fn () => expect($this->review->refresh()->toApi())->toMatchArray(['status' => 'skipped', 'reason' => 'window_closed']));

        $second = inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('RT-1', OrderStatus::Shipped, DeliveryStatus::OutForDelivery)));
        inWs($this->ws, fn () => app(RecordOrder::class)->handle(shipOrder('RT-1', OrderStatus::Delivered, DeliveryStatus::Delivered)));
        inWs($this->ws, fn () => app(ManageOrder::class)->moveTo(Order::query()->findOrFail($second->id), OrderStatus::Returned, null));
        $this->travel(25)->hours();
        $row = inWs($this->ws, fn () => OrderMessage::query()->where('order_id', $second->id)->where('kind', 'review')->sole());
        inWs($this->ws, function () use ($row): void {
            SendReviewRequest::dispatch($row->id);
        });
        inWs($this->ws, fn () => expect($row->refresh()->reason)->toBe('not_delivered'));
    });

    it('is not sent to a customer who said STOP (a review request is not about the delivery itself)', function (): void {
        inWs($this->ws, function (): void {
            app(ContactConsents::class)->revoke($this->order->contact_id, ConsentPurpose::Utility, ConsentSource::StopWord, null);
        });
        $this->travel(25)->hours();
        inWs($this->ws, function (): void {
            SendReviewRequest::dispatch($this->review->id);
        });
        inWs($this->ws, fn () => expect($this->review->refresh()->toApi())->toMatchArray(['status' => 'skipped', 'reason' => 'opted_out']));
    });

    it('needs marketing consent when Meta approved the review template as marketing', function (): void {
        app(FakeWhatsApp::class)->templates['review_v1'] = new Template('review_v1', 'ar', 'approved', 'marketing', [['type' => 'BODY', 'text' => '{{1}} {{2}}']]);
        inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['review' => ['template_name' => 'review_v1']])->assertOk();
        $this->travel(25)->hours();
        inWs($this->ws, function (): void {
            SendReviewRequest::dispatch($this->review->id);
        });
        inWs($this->ws, fn () => expect($this->review->refresh()->toApi())->toMatchArray(['status' => 'skipped', 'reason' => 'no_marketing_consent']));
    });
});

it('lets agents see the settings but only managers change them, and validates them', function (): void {
    inboxAs($this->owner['headers'])->getJson('/v1/couriers/settings')->assertOk()
        ->assertJsonPath('data.updates.out_for_delivery.enabled', true)->assertJsonPath('data.updates.delivered.enabled', true)
        ->assertJsonPath('data.updates.picked_up.enabled', false)->assertJsonPath('data.review.enabled', false)
        ->assertJsonPath('data.review.delay_hours', 24)->assertJsonPath('data.providers', ['fake']);
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson('/v1/couriers/settings')->assertOk();
    inboxAs($agent['headers'])->putJson('/v1/couriers/settings', ['review' => ['enabled' => true]])->assertForbidden();
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['review' => ['link' => 'http://insecure.example']])->assertUnprocessable();
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['review' => ['delay_hours' => 0]])->assertUnprocessable();
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['updates' => ['shipped' => ['enabled' => true]]])->assertUnprocessable();
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['updates' => ['delivered' => ['template_name' => 'Bad Name']]])->assertUnprocessable();
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['number_id' => '00000000-0000-0000-0000-000000000000'])->assertUnprocessable();
    $other = ownerWithWorkspace('Other Store');
    inboxAs($other['headers'])->getJson('/v1/couriers/settings')->assertOk()->assertJsonPath('data.review.link', null);
});

it('never calls WhatsApp from a System Lab workspace', function (): void {
    Catalog::table('workspaces')->where('id', $this->ws)->update(['sandbox' => true]);
    app()->forgetInstance(SandboxWorkspaces::class);
    $lab = inWs($this->ws, fn (): array => app(LabNumbers::class)->create());
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['number_id' => $lab['id'], 'updates' => ['out_for_delivery' => ['template_name' => 'order_confirmation_ar']]])->assertOk();
    Http::fake();
    $tracking = bookShipment($this->owner['headers'], $this->order->id)->json('data.tracking_number');
    courierSays([courierEvent($tracking, 'OUT_FOR_DELIVERY', 'e1')])->assertOk();

    Queue::assertPushed(SendOutgoingMessage::class, function (SendOutgoingMessage $job): bool {
        app(TenantContext::class)->run($this->ws, fn () => app()->call([$job, 'handle']));

        return true;
    });
    Http::assertNothingSent();
    inWs($this->ws, fn () => expect(Message::query()->where('number_id', $lab['id'])->sole()->status->value)->toBeIn(['sent', 'failed']));
});

it('routes a courier\'s webhook to a workspace on a second shard', function (): void {
    useSecondShard();
    config(['shards.placement' => 2]);
    try {
        $owner = User::factory()->create();
        $ws = app(CreateWorkspace::class)->handle('Shard Two', $owner->id, app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id)->id;
        expect(shardOf($ws)->getName())->toBe('shard_2');
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws];
        $number = inWs($ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-S2', ['api_key' => 'k']));
        deliver($number, customerWrites(pnid: 'PNID-S2', id: 'wamid.S2'));
        $order = inWs($ws, fn () => app(RecordOrder::class)->handle(shipOrder('S2-1')));
        $tracking = bookShipment($headers, $order->id, 's2')->assertCreated()->json('data.tracking_number');

        courierSays([courierEvent($tracking, 'OUT_FOR_DELIVERY', 's2-e1')])->assertOk()->assertJson(['accepted' => 1]);
        expect(inWs($ws, fn () => Order::query()->find($order->id)->delivery_status?->value))->toBe('out_for_delivery')
            ->and(inWs($ws, fn (): int => OrderMessage::query()->where('order_id', $order->id)->count()))->toBe(1)
            ->and(DB::connection('pgsql')->table('couriers_shipments')->where('order_id', $order->id)->exists())->toBeFalse();
        inboxAs($this->owner['headers'])->getJson("/v1/orders/{$order->id}/shipment")->assertNotFound();
    } finally {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    }
});

it('checks the signature on the raw body with the configured secret, and refuses without one', function (): void {
    config(['trik.couriers.fake.secret' => 's3cret']);
    $body = '{"events":[]}';
    (new FakeCourier)->verifyWebhook($body, ['x-fake-courier-signature' => [FakeCourier::sign($body, 's3cret')]]);
    expect(fn () => (new FakeCourier)->verifyWebhook($body.' ', ['x-fake-courier-signature' => [FakeCourier::sign($body, 's3cret')]]))->toThrow(InvalidWebhook::class)
        ->and(fn () => (new FakeCourier)->verifyWebhook($body, []))->toThrow(InvalidWebhook::class);
    config(['trik.couriers.fake.secret' => null]);
    expect(fn () => (new FakeCourier)->verifyWebhook($body, ['x-fake-courier-signature' => [FakeCourier::sign($body, '')]]))->toThrow(InvalidWebhook::class);
});

it('tells the customer once per status through out for delivery, a failed attempt and out for delivery again', function (): void {
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['updates' => ['failed_attempt' => ['enabled' => true]]])->assertOk();
    $tracking = bookShipment($this->owner['headers'], $this->order->id)->json('data.tracking_number');

    courierSays([courierEvent($tracking, 'OUT_FOR_DELIVERY', 'q1')])->assertOk();
    courierSays([courierEvent($tracking, 'DELIVERY_FAILED', 'q2')])->assertOk();
    courierSays([courierEvent($tracking, 'OUT_FOR_DELIVERY', 'q3')])->assertOk();
    courierSays([courierEvent($tracking, 'DELIVERED', 'q4')])->assertOk();

    inWs($this->ws, function (): void {
        $kinds = OrderMessage::query()->orderBy('created_at')->orderBy('id')->pluck('kind')->map(fn ($k) => $k instanceof BackedEnum ? $k->value : (string) $k)->all();
        expect($kinds)->toHaveCount(3)->and(array_count_values($kinds))->toBe(['out_for_delivery' => 1, 'failed_attempt' => 1, 'delivered' => 1])
            ->and(customerMessages())->toHaveCount(3)
            ->and(Order::query()->find($this->order->id)->status->value)->toBe('delivered');
    });
});

it('refuses a number that belongs to another workspace in the settings', function (): void {
    $other = ownerWithWorkspace('Other Store');
    $theirs = inWs($other['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-OTHER', ['api_key' => 'k']));

    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['number_id' => $theirs->id])->assertUnprocessable();
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['number_id' => $this->number->id])->assertOk();
});
