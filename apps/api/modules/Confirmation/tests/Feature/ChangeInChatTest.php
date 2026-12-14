<?php

declare(strict_types=1);

use App\Support\Privacy\DataSubject;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Confirmation\Application\Jobs\AdvanceRun;
use Modules\Confirmation\Infrastructure\Models\AddressRequest;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrdersPersonalData;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderChangeRequest;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

function chOrder(string $id = 'CH-1', int $qty = 1): OrderInput
{
    return new OrderInput(OrderSource::Shopify, $id, '#'.$id, '01012345678', 'Mona',
        new Address(raw: '12 شارع التحرير الدقي', governorate: Governorate::Giza, area: 'الدقي', street: 'شارع التحرير', building: '12'),
        [new OrderItemInput('فستان', $qty, 90000, 'DRS', 'M')], now(), shipping: 5000);
}

/** The customer taps a reply button (on the template, or on a session message). */
function chTap(WhatsAppNumber $number, string $payload, string $id): void
{
    deliver($number, CloudApi::wrap('PNID-1', [
        'messages' => [['from' => '201012345678', 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $payload, 'title' => 'x']]]],
    ]));
}

/** @return array<string, string> the last interactive message's buttons: id => title */
function chLastButtons(): array
{
    $m = Message::query()->where('direction', 'out')->where('type', 'interactive')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();

    return collect($m->body['interactive']['action']['buttons'])->mapWithKeys(fn (array $b): array => [$b['reply']['id'] => $b['reply']['title']])->all();
}

function chLastOut(): Message
{
    return Message::query()->where('direction', 'out')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
}

function chApprove(array $headers, string $order, string $request, array $body = [], string $key = 'ap-1')
{
    return inboxAs([...$headers, 'Idempotency-Key' => $key])->postJson("/v1/orders/{$order}/change-requests/{$request}/approve", $body);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', [
        'enabled' => true, 'template_name' => 'order_confirmation', 'template_language' => 'ar', 'escalate_after_minutes' => 60,
    ])->assertOk()->assertJsonPath('data.change_options', true);
    $this->order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(chOrder()));
    $this->run = inWs($this->ws, fn () => ConfirmationRun::query()->sole());
});

describe('when the customer taps Change', function (): void {
    beforeEach(function (): void {
        chTap($this->number, "trik:c1:change:{$this->run->id}", 'wamid.CH');
    });

    it('offers what to change, takes their words, and a person applies the change in one call', function (): void {
        inWs($this->ws, function (): void {
            expect($this->run->refresh()->status->value)->toBe('awaiting_change')
                ->and(chLastButtons())->toBe([
                    "trik:c1:change_address:{$this->run->id}" => 'العنوان',
                    "trik:c1:change_items:{$this->run->id}" => 'المنتجات أو الكمية',
                    "trik:c1:change_other:{$this->run->id}" => 'حاجة تانية',
                ]);
        });

        chTap($this->number, "trik:c1:change_items:{$this->run->id}", 'wamid.CI');
        inWs($this->ws, fn () => expect(OrderChangeRequest::query()->sole()->toApi())->toMatchArray(['kind' => 'items', 'status' => 'collecting', 'source' => 'customer'])
            ->and(chLastOut()->body['text']['body'])->toBe(trans('confirmation::change.ask_items', [], 'ar')));

        deliver($this->number, customerWrites(text: 'عايزة اتنين مقاس L بدل واحد M', id: 'wamid.W1'));
        $request = inWs($this->ws, fn () => OrderChangeRequest::query()->sole());
        inWs($this->ws, function () use ($request): void {
            $order = Order::query()->find($this->order->id);
            expect($request->status->value)->toBe('pending')
                ->and($request->customer_text)->toBe('عايزة اتنين مقاس L بدل واحد M')
                ->and($this->run->refresh()->status->value)->toBe('escalated')
                ->and($order->needs_call_reason)->toBe('change_requested')
                ->and(chLastOut()->body['text']['body'])->toBe(trans('confirmation::change.received', [], 'ar'));
        });
        inboxAs($this->owner['headers'])->getJson("/v1/orders/{$this->order->id}")->assertOk()
            ->assertJsonPath('data.change_request.status', 'pending')->assertJsonPath('data.change_request.customer_text', 'عايزة اتنين مقاس L بدل واحد M');
        expect(collect($this->realtime->sent)->where('data.type', 'change_request.updated')->pluck('data.status')->all())->toContain('collecting', 'pending');

        // the agent applies it: items replaced, totals computed again, the customer asked to confirm the new version
        chApprove($this->owner['headers'], $this->order->id, $request->id, ['items' => [['title' => 'فستان', 'variant' => 'L', 'sku' => 'DRS', 'quantity' => 2, 'unit_price' => 90000]]])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.applied.total', 2 * 90000 + 5000);
        inWs($this->ws, function (): void {
            $order = Order::query()->find($this->order->id);
            expect($order->total)->toBe(185000)->and($order->cod_amount)->toBe(185000)->and($order->subtotal)->toBe(180000)
                ->and($order->items()->get()->map(fn ($i) => [$i->variant, $i->quantity])->all())->toBe([['L', 2]])
                ->and($order->items_edited_at)->not->toBeNull()
                ->and($order->needs_call_at)->toBeNull()
                ->and($this->run->refresh()->status->value)->toBe('sent')
                ->and(chLastButtons())->toHaveKeys(["trik:c1:confirm:{$this->run->id}", "trik:c1:change:{$this->run->id}", "trik:c1:cancel:{$this->run->id}"])
                ->and(chLastOut()->body['interactive']['body']['text'])->toContain('#CH-1')->toContain('2 × فستان (L)')->toContain('1,850 ج.م')
                ->and(DB::table('orders_events')->where('order_id', $order->id)->pluck('type')->all())
                ->toContain('change_menu_sent', 'change_requested', 'change_request_details', 'items_changed', 'change_approved', 'confirmation_reask');
        });

        chTap($this->number, "trik:c1:confirm:{$this->run->id}", 'wamid.OK');
        inWs($this->ws, fn () => expect(Order::query()->find($this->order->id)->status->value)->toBe('confirmed'));

        // the store's later update keeps the items the customer asked for (until written back)
        inWs($this->ws, fn () => app(RecordOrder::class)->handle(chOrder(qty: 1)));
        inWs($this->ws, fn () => expect(Order::query()->find($this->order->id)->total)->toBe(185000));
    });

    it('asks again with the confirmation template when the window closed meanwhile', function (): void {
        chTap($this->number, "trik:c1:change_other:{$this->run->id}", 'wamid.CO');
        deliver($this->number, customerWrites(text: 'ممكن التوصيل يوم السبت؟', id: 'wamid.W1'));
        $request = inWs($this->ws, fn () => OrderChangeRequest::query()->sole());
        expect($request->kind)->toBe('other');

        $this->travel(25)->hours();
        chApprove($this->owner['headers'], $this->order->id, $request->id)->assertOk()->assertJsonPath('data.applied', null);
        inWs($this->ws, function (): void {
            $out = chLastOut();
            expect($out->type)->toBe('template')->and($out->body['template']['name'])->toBe('order_confirmation')
                ->and($this->run->refresh()->status->value)->toBe('sent')->and($this->run->reminders_sent)->toBe(0);
        });
    });

    it('changes the address in chat, then asks to confirm the order with it', function (): void {
        chTap($this->number, "trik:c1:change_address:{$this->run->id}", 'wamid.CA');
        inWs($this->ws, fn () => expect(AddressRequest::query()->sole()->trigger)->toBe('change')
            ->and($this->run->refresh()->status->value)->toBe('awaiting_address'));

        deliver($this->number, customerWrites(text: '5 ش عباس العقاد مدينة نصر القاهرة عمارة 7 الدور 2', id: 'wamid.ADR'));
        inWs($this->ws, function (): void {
            $order = Order::query()->find($this->order->id);
            expect($order->address)->toMatchArray(['governorate' => 'C', 'street' => 'شارع عباس العقاد'])
                ->and($order->status->value)->toBe('confirming') // not confirmed: the customer is asked again
                ->and($this->run->refresh()->status->value)->toBe('sent')
                ->and(chLastOut()->body['interactive']['body']['text'])->toContain('سجلنا العنوان الجديد')
                ->and(chLastButtons())->toHaveKey("trik:c1:confirm:{$this->run->id}");
        });
        chTap($this->number, "trik:c1:confirm:{$this->run->id}", 'wamid.OK');
        inWs($this->ws, fn () => expect(Order::query()->find($this->order->id)->status->value)->toBe('confirmed'));
    });

    it('hands it to a person when the customer does not say what to change', function (): void {
        $this->travel(61)->minutes();
        // what confirmation:tick queues once the run is due (TickTest covers the tick itself)
        inWs($this->ws, function (): void {
            AdvanceRun::dispatch($this->run->id);
        });
        inWs($this->ws, fn () => expect($this->run->refresh()->status->value)->toBe('escalated')->and($this->run->outcome)->toBe('change_no_reply')
            ->and(Order::query()->find($this->order->id)->needs_call_reason)->toBe('change_no_reply'));
    });

    it('drops the request when the customer confirms after all, or the order is cancelled', function (): void {
        chTap($this->number, "trik:c1:change_items:{$this->run->id}", 'wamid.CI');
        chTap($this->number, "trik:c1:confirm:{$this->run->id}", 'wamid.OK');
        inWs($this->ws, fn () => expect(OrderChangeRequest::query()->sole()->status->value)->toBe('cancelled')
            ->and(Order::query()->find($this->order->id)->status->value)->toBe('confirmed'));
        // an old option does nothing now
        chTap($this->number, "trik:c1:change_other:{$this->run->id}", 'wamid.OLD');
        inWs($this->ws, fn () => expect(OrderChangeRequest::query()->count())->toBe(1));
    });

    it('ignores a menu option sent by someone else, or into another workspace, with this run\'s id', function (): void {
        // another customer of the same workspace replays the option's id
        deliver($this->number, CloudApi::wrap('PNID-1', ['messages' => [['from' => '201099999999', 'id' => 'wamid.F1', 'timestamp' => (string) now()->getTimestamp(),
            'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => "trik:c1:change_items:{$this->run->id}", 'title' => 'x']]]]]));
        // a customer of another workspace sends it to that workspace's number
        $other = ownerWithWorkspace('Other Store')['workspace'];
        $otherNumber = inWs($other, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-9', ['api_key' => 'k']));
        deliver($otherNumber, CloudApi::wrap('PNID-9', ['messages' => [['from' => '201012345678', 'id' => 'wamid.F2', 'timestamp' => (string) now()->getTimestamp(),
            'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => "trik:c1:change_other:{$this->run->id}", 'title' => 'x']]]]]));

        inWs($this->ws, fn () => expect(OrderChangeRequest::query()->count())->toBe(0)
            ->and($this->run->refresh()->status->value)->toBe('awaiting_change'));
        inWs($other, fn () => expect(OrderChangeRequest::query()->count())->toBe(0));
    });
});

describe('the agent\'s decision', function (): void {
    beforeEach(function (): void {
        chTap($this->number, "trik:c1:change:{$this->run->id}", 'wamid.CH');
        chTap($this->number, "trik:c1:change_items:{$this->run->id}", 'wamid.CI');
        deliver($this->number, customerWrites(text: 'عايزة اتنين', id: 'wamid.W1'));
        $this->request = inWs($this->ws, fn () => OrderChangeRequest::query()->sole());
    });

    it('rejects without writing to the customer, and refuses a decided request', function (): void {
        $before = inWs($this->ws, fn () => Message::query()->where('direction', 'out')->count());
        inboxAs($this->owner['headers'])->postJson("/v1/orders/{$this->order->id}/change-requests/{$this->request->id}/reject", ['reason' => 'out of stock'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.reason', 'out of stock');
        inWs($this->ws, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe($before));
        chApprove($this->owner['headers'], $this->order->id, $this->request->id)->assertConflict()->assertJsonPath('code', 'change-request-closed');
        inboxAs($this->owner['headers'])->getJson("/v1/orders/{$this->order->id}/change-requests")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'rejected');
    });

    it('needs the new items for an items change, and refuses an order that shipped', function (): void {
        chApprove($this->owner['headers'], $this->order->id, $this->request->id)->assertUnprocessable()->assertJsonPath('code', 'items-required');
        chApprove($this->owner['headers'], $this->order->id, $this->request->id, ['items' => [['title' => 'x', 'quantity' => 1, 'unit_price' => 100]], 'discount' => 999999], 'ap-2')
            ->assertUnprocessable()->assertJsonPath('code', 'discount-too-large');
        inWs($this->ws, fn () => Order::query()->whereKey($this->order->id)->update(['status' => 'shipped']));
        chApprove($this->owner['headers'], $this->order->id, $this->request->id, ['items' => [['title' => 'x', 'quantity' => 1, 'unit_price' => 100]]], 'ap-3')
            ->assertConflict()->assertJsonPath('code', 'order-not-editable');
    });

    it('refuses other workspaces and people who cannot change orders; telling the customer needs inbox reply', function (): void {
        $other = ownerWithWorkspace('Other Store');
        chApprove($other['headers'], $this->order->id, $this->request->id, ['items' => [['title' => 'x', 'quantity' => 1, 'unit_price' => 1]]])->assertNotFound();
        inboxAs($other['headers'])->postJson("/v1/orders/{$this->order->id}/change-requests/{$this->request->id}/reject")->assertNotFound();
        inboxAs($other['headers'])->getJson("/v1/orders/{$this->order->id}/change-requests")->assertNotFound();
        // another order's request id under this order
        $second = inWs($this->ws, fn () => app(RecordOrder::class)->handle(chOrder('CH-2')));
        chApprove($this->owner['headers'], $second->id, $this->request->id, [], 'ap-x')->assertNotFound();

        $make = function (array $permissions): array {
            $user = User::factory()->create();
            $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'R'.count($permissions), 'permissions' => $permissions]));
            WorkspaceMember::query()->create(['workspace_id' => $this->ws, 'user_id' => $user->id, 'role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);

            return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Workspace-Id' => $this->ws];
        };
        $viewer = $make(['orders.orders.view']);
        chApprove($viewer, $this->order->id, $this->request->id, ['items' => [['title' => 'x', 'quantity' => 1, 'unit_price' => 1]]])->assertForbidden();
        inboxAs($viewer)->getJson("/v1/orders/{$this->order->id}/change-requests")->assertOk();
        $updater = $make(['orders.orders.view', 'orders.orders.update']);
        chApprove($updater, $this->order->id, $this->request->id, ['items' => [['title' => 'x', 'quantity' => 1, 'unit_price' => 1]]], 'ap-u')->assertForbidden();
        chApprove($updater, $this->order->id, $this->request->id, ['items' => [['title' => 'x', 'quantity' => 1, 'unit_price' => 1]], 'notify' => false], 'ap-u2')->assertOk();
        inboxAs($this->owner['headers'])->postJson("/v1/orders/{$this->order->id}/change-requests/{$this->request->id}/approve")->assertStatus(400); // Idempotency-Key
    });
});

it('keeps the customer\'s words in privacy exports and clears them on redaction', function (): void {
    chTap($this->number, "trik:c1:change:{$this->run->id}", 'wamid.CH');
    chTap($this->number, "trik:c1:change_other:{$this->run->id}", 'wamid.CO');
    deliver($this->number, customerWrites(text: 'غيروا الميعاد للسبت', id: 'wamid.W1'));
    $subject = new DataSubject(phones: ['201012345678']);

    inWs($this->ws, function () use ($subject): void {
        $export = app(OrdersPersonalData::class)->export($subject);
        expect($export[0]['change_requests'][0])->toMatchArray(['kind' => 'other', 'text' => 'غيروا الميعاد للسبت', 'status' => 'pending']);
        OrderChangeRequest::query()->update(['reason' => 'Mona asked us on the phone']); // typed by a person
        app(OrdersPersonalData::class)->redact($subject);
        expect(OrderChangeRequest::query()->sole()->customer_text)->toBeNull()->and(OrderChangeRequest::query()->sole()->contact_phone)->toBe('')
            ->and(OrderChangeRequest::query()->sole()->reason)->toBeNull();
    });
});
