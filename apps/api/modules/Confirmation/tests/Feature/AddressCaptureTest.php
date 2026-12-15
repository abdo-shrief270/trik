<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Confirmation\Application\Jobs\ExpireAddressRequest;
use Modules\Confirmation\Infrastructure\Models\AddressRequest;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Application\LabNumbers;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

function vagueOrder(string $id = 'V-1', string $raw = 'جنب الجامع'): OrderInput
{
    return new OrderInput(OrderSource::Shopify, $id, '#'.$id, '01012345678', 'Mona', new Address(raw: $raw),
        [new OrderItemInput('فستان', 1, 90000)], now(), shipping: 5000);
}

function tapConfirm(WhatsAppNumber $number, string $runId, string $id = 'wamid.TAP'): void
{
    deliver($number, CloudApi::wrap('PNID-1', [
        'messages' => [['from' => '201012345678', 'id' => $id, 'timestamp' => (string) time(), 'type' => 'button', 'button' => ['text' => 'تأكيد', 'payload' => "trik:c1:confirm:{$runId}"]]],
    ]));
}

function sendPin(WhatsAppNumber $number, string $id, float $lat = 29.96, float $lng = 31.25): void
{
    deliver($number, CloudApi::wrap('PNID-1', [
        'messages' => [['from' => '201012345678', 'id' => $id, 'timestamp' => (string) time(), 'type' => 'location', 'location' => ['latitude' => $lat, 'longitude' => $lng]]],
    ]));
}

/** @return list<string> */
function textsSent(): array
{
    return Message::query()->where('direction', 'out')->where('type', 'text')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Message $m): string => $m->body['text']['body'])->all();
}

function askAddress(array $headers, string $orderId, string $key = 'k-1')
{
    return inboxAs([...$headers, 'Idempotency-Key' => $key])->postJson("/v1/orders/{$orderId}/address-request");
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    // off until the seller turns it on (decided 2026-12-14)
    inboxAs($this->owner['headers'])->getJson('/v1/confirmation/settings')->assertOk()->assertJsonPath('data.address_capture', false);
    inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', [
        'enabled' => true, 'template_name' => 'order_confirmation', 'template_language' => 'ar', 'escalate_after_minutes' => 60,
    ])->assertOk()->assertJsonPath('data.address_capture', false);
    inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['address_capture' => true])->assertOk()->assertJsonPath('data.address_capture', true);
});

describe('when the customer confirms an order whose address needs a fix', function (): void {
    beforeEach(function (): void {
        $this->order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(vagueOrder()));
        $this->run = inWs($this->ws, fn () => ConfirmationRun::query()->sole());
        tapConfirm($this->number, $this->run->id);
    });

    it('asks for the address in chat, then confirms the order once it can place it', function (): void {
        inWs($this->ws, function (): void {
            $request = AddressRequest::query()->sole();
            expect($this->run->refresh()->status->value)->toBe('awaiting_address')
                ->and($request->toApi())->toMatchArray(['status' => 'awaiting', 'trigger' => 'confirmation', 'channel' => 'session', 'asked' => 'address', 'replies' => 0])
                ->and(textsSent()[0])->toContain('ابعتلنا العنوان')->toContain('#V-1')->toContain('950 ج.م')
                ->and(Order::query()->find($this->order->id)->status->value)->toBe('confirming');
        });

        deliver($this->number, customerWrites(text: '١٢ ش التحرير الدقي عمارة ٥ الدور ٣', id: 'wamid.R1'));

        inWs($this->ws, function (): void {
            $order = Order::query()->find($this->order->id);
            expect($order->status->value)->toBe('confirmed')
                ->and($order->address)->toMatchArray(['raw' => 'جنب الجامع', 'governorate' => 'GZ', 'area' => 'الدقي', 'street' => 'شارع التحرير', 'building' => '12', 'floor' => '3'])
                ->and($order->address_fixed_at)->not->toBeNull()
                ->and($order->address_confidence)->toBeGreaterThanOrEqual(60)
                ->and($this->run->refresh()->status->value)->toBe('resolved')->and($this->run->outcome)->toBe('confirmed')
                ->and(AddressRequest::query()->sole()->toApi())->toMatchArray(['status' => 'completed', 'outcome' => 'captured', 'replies' => 1])
                ->and(last(textsSent()))->toBe('تم تأكيد طلبك ✅ هنبلغك أول ما يتشحن.')
                ->and(DB::table('orders_events')->where('order_id', $order->id)->orderBy('created_at')->orderBy('id')->pluck('type')->all())
                ->toContain('address_requested', 'address_reply', 'address_captured');
        });
        expect(collect($this->realtime->sent)->pluck('data.type'))->toContain('address_request.updated');
    });

    it('asks one focused follow-up, then hands it to a person', function (): void {
        deliver($this->number, customerWrites(text: 'جنب الجامع الكبير', id: 'wamid.R1'));
        inWs($this->ws, fn () => expect(AddressRequest::query()->sole()->toApi())->toMatchArray(['status' => 'awaiting', 'asked' => 'area', 'replies' => 1])
            ->and(last(textsSent()))->toBe(trans('confirmation::address.follow_up.area', [], 'ar')));

        deliver($this->number, customerWrites(text: 'ورا الفرن', id: 'wamid.R2'));
        inWs($this->ws, function (): void {
            $order = Order::query()->find($this->order->id);
            expect(AddressRequest::query()->sole()->toApi())->toMatchArray(['status' => 'escalated', 'outcome' => 'address_unclear', 'replies' => 2])
                ->and($this->run->refresh()->status->value)->toBe('escalated')
                ->and($order->needs_call_reason)->toBe('address_unclear')
                ->and($order->status->value)->toBe('confirming')
                ->and(last(textsSent()))->toBe(trans('confirmation::address.escalated', [], 'ar'));
        });
        expect(collect($this->realtime->sent)->firstWhere('data.type', 'confirmation.escalated')['data'])->toMatchArray(['reason' => 'address_unclear']);
    });

    it('reads the follow-up together with the first reply', function (): void {
        deliver($this->number, customerWrites(text: 'ش التحرير عمارة 5', id: 'wamid.R1'));
        inWs($this->ws, fn () => expect(AddressRequest::query()->sole()->asked)->toBe('area'));

        deliver($this->number, customerWrites(text: 'الدقي', id: 'wamid.R2'));
        inWs($this->ws, fn () => expect(Order::query()->find($this->order->id)->address)->toMatchArray(['governorate' => 'GZ', 'area' => 'الدقي', 'street' => 'شارع التحرير', 'building' => '5']));
    });

    it('takes a location pin, and keeps it with the address', function (): void {
        sendPin($this->number, 'wamid.PIN');
        inWs($this->ws, fn () => expect(AddressRequest::query()->sole()->location)->toMatchArray(['latitude' => 29.96, 'longitude' => 31.25]));

        deliver($this->number, customerWrites(text: 'المعادي ش 9 عمارة 4', id: 'wamid.R2'));
        inWs($this->ws, function (): void {
            $order = Order::query()->find($this->order->id);
            expect($order->address['area'])->toBe('المعادي')
                ->and($order->address_check['location'])->toMatchArray(['latitude' => 29.96, 'longitude' => 31.25])
                ->and(array_column($order->address_check['reasons'], 'code'))->toContain('location_pin');
        });
    });

    it('hands it to a person when the customer does not answer in time', function (): void {
        // what confirmation:tick queues once expires_at passes (TickTest covers the tick itself)
        $this->travel(61)->minutes();
        inWs($this->ws, function (): void {
            ExpireAddressRequest::dispatch(AddressRequest::query()->sole()->id);
        });

        inWs($this->ws, fn () => expect(AddressRequest::query()->sole()->outcome)->toBe('address_no_reply')
            ->and(Order::query()->find($this->order->id)->needs_call_reason)->toBe('address_no_reply'));
    });

    it('ignores a second Confirm and the same reply twice', function (): void {
        tapConfirm($this->number, $this->run->id, 'wamid.TAP2');
        inWs($this->ws, fn () => expect(AddressRequest::query()->count())->toBe(1)->and(textsSent())->toHaveCount(1));
    });

    it('stops waiting when the team settles the order', function (): void {
        inboxAs($this->owner['headers'])->postJson("/v1/orders/{$this->order->id}/cancel")->assertOk();

        inWs($this->ws, fn () => expect(AddressRequest::query()->sole()->outcome)->toBe('settled_elsewhere')
            ->and($this->run->refresh()->outcome)->toBe('settled_elsewhere'));
        deliver($this->number, customerWrites(text: '12 ش التحرير الدقي', id: 'wamid.LATE'));
        inWs($this->ws, fn () => expect(Order::query()->find($this->order->id)->address_fixed_at)->toBeNull());
    });

    it('stops waiting when a person fixes the address, and leaves confirming to them', function (): void {
        inboxAs($this->owner['headers'])->patchJson("/v1/orders/{$this->order->id}", ['address' => ['governorate' => 'C', 'area' => 'المعادي', 'street' => 'شارع 9']])->assertOk();

        inWs($this->ws, fn () => expect(AddressRequest::query()->sole()->outcome)->toBe('fixed_by_agent')
            ->and($this->run->refresh()->outcome)->toBe('address_fixed')
            ->and(Order::query()->find($this->order->id)->needs_call_reason)->toBe('address_fixed'));
    });
});

describe('asking from the inbox', function (): void {
    beforeEach(function (): void {
        $this->order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(vagueOrder()));
    });

    it('sends a session message inside the window, once (idempotent)', function (): void {
        deliver($this->number, customerWrites(text: 'السلام عليكم', id: 'wamid.HI'));
        $first = askAddress($this->owner['headers'], $this->order->id)->assertCreated()->json('data');
        $again = askAddress($this->owner['headers'], $this->order->id, 'k-2')->assertOk()->json('data');

        expect($first)->toMatchArray(['status' => 'awaiting', 'trigger' => 'agent', 'channel' => 'session', 'requested_by' => $this->owner['user']->id])
            ->and($again['id'])->toBe($first['id']);
        inWs($this->ws, fn () => expect(textsSent())->toHaveCount(1));
        inboxAs($this->owner['headers'])->getJson("/v1/orders/{$this->order->id}/address-request")->assertOk()->assertJsonPath('data.id', $first['id']);

        deliver($this->number, customerWrites(text: '5 Makram Ebeid St, Nasr City, building 3', id: 'wamid.R1'));
        inWs($this->ws, function (): void {
            $order = Order::query()->find($this->order->id);
            expect($order->address)->toMatchArray(['governorate' => 'C', 'area' => 'مدينة نصر'])
                ->and($order->status->value)->toBe('confirming') // an agent's request does not confirm
                ->and(last(textsSent()))->toStartWith('شكراً! سجلنا العنوان');
        });
    });

    it('uses the address template outside the window, and refuses without one', function (): void {
        askAddress($this->owner['headers'], $this->order->id)->assertConflict()->assertJsonPath('code', 'window-closed');

        inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['address_template_name' => 'address_request'])->assertOk();
        askAddress($this->owner['headers'], $this->order->id, 'k-2')->assertCreated()->assertJsonPath('data.channel', 'template');

        inWs($this->ws, fn () => expect(Message::query()->where('type', 'template')->get()->map(fn (Message $m) => $m->body['template'])->firstWhere('name', 'address_request'))
            ->toMatchArray(['components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Mona'], ['type' => 'text', 'text' => '#V-1']]]]]));
    });

    it('writes in English when the confirmation template is English', function (): void {
        inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['template_language' => 'en_US'])->assertOk();
        deliver($this->number, customerWrites(text: 'hello', id: 'wamid.HI'));
        askAddress($this->owner['headers'], $this->order->id)->assertCreated();

        inWs($this->ws, fn () => expect(textsSent()[0])->toStartWith('Hi Mona')->toContain('950 EGP'));
    });

    it('refuses orders that are settled, other workspaces\' orders and people who cannot change orders', function (): void {
        deliver($this->number, customerWrites(text: 'السلام عليكم', id: 'wamid.HI'));
        $viewer = User::factory()->create();
        $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Viewer', 'permissions' => ['orders.orders.view']]));
        WorkspaceMember::query()->create(['workspace_id' => $this->ws, 'user_id' => $viewer->id, 'role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);
        $viewerHeaders = ['Authorization' => 'Bearer '.$viewer->createToken('t')->plainTextToken, 'X-Workspace-Id' => $this->ws];

        askAddress($viewerHeaders, $this->order->id)->assertForbidden();
        inboxAs($viewerHeaders)->getJson("/v1/orders/{$this->order->id}/address-request")->assertOk()->assertJsonPath('data', null);

        $other = ownerWithWorkspace('Other Store');
        askAddress($other['headers'], $this->order->id)->assertNotFound();
        inboxAs($other['headers'])->getJson("/v1/orders/{$this->order->id}/address-request")->assertNotFound();
        inboxAs($this->owner['headers'])->postJson("/v1/orders/{$this->order->id}/address-request")->assertStatus(400); // Idempotency-Key required

        $agent = teammate($this->ws, WorkspaceRole::Agent);
        inboxAs($agent['headers'])->postJson("/v1/orders/{$this->order->id}/cancel")->assertOk();
        askAddress($agent['headers'], $this->order->id)->assertConflict()->assertJsonPath('code', 'order-not-pending');
        inWs($this->ws, fn () => expect(AddressRequest::query()->count())->toBe(0));
    });

    it('never calls WhatsApp from a System Lab workspace', function (): void {
        Catalog::table('workspaces')->where('id', $this->ws)->update(['sandbox' => true]);
        app()->forgetInstance(SandboxWorkspaces::class); // it remembers the answer
        $lab = inWs($this->ws, fn (): array => app(LabNumbers::class)->create());
        inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['number_id' => $lab['id'], 'address_template_name' => 'address_request'])->assertOk();
        inWs($this->ws, fn () => WhatsAppNumber::query()->whereKey($this->number->id)->update(['status' => 'disconnected']));
        Http::fake();

        askAddress($this->owner['headers'], $this->order->id)->assertCreated();
        Queue::assertPushed(SendOutgoingMessage::class, function (SendOutgoingMessage $job): bool {
            app(TenantContext::class)->run($this->ws, fn () => app()->call([$job, 'handle']));

            return true;
        });

        Http::assertNothingSent();
        // the lab provider answered (it refuses a template it hasn't approved, as Meta would): nothing left the machine
        inWs($this->ws, fn () => expect(Message::query()->where('number_id', $lab['id'])->sole()->status->value)->toBeIn(['sent', 'failed']));
    });

    it('works for a workspace on a second shard', function (): void {
        useSecondShard();
        config(['shards.placement' => 2]);
        try {
            $owner = User::factory()->create();
            $ws = app(CreateWorkspace::class)->handle('Shard Two', $owner->id, app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id)->id;
            expect(shardOf($ws)->getName())->toBe('shard_2');
            $headers = ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws];
            $number = inWs($ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-S2', ['api_key' => 'k']));
            inboxAs($headers)->putJson('/v1/confirmation/settings', ['address_template_name' => 'address_request'])->assertOk();
            $order = inWs($ws, fn () => app(RecordOrder::class)->handle(vagueOrder('S2-1')));

            $data = askAddress($headers, $order->id)->assertCreated()->json('data');
            // the app connections see their own uncommitted rows (the owner ones cannot, in the two-shard suite)
            expect(inWs($ws, fn (): bool => shardOf($ws)->table('confirmation_address_requests')->where('id', $data['id'])->exists()))->toBeTrue()
                ->and(DB::connection('pgsql')->table('confirmation_address_requests')->where('id', $data['id'])->exists())->toBeFalse();
            // the first workspace can't see it
            askAddress($this->owner['headers'], $order->id, 'k-x')->assertNotFound();
            expect($number->id)->not->toBeEmpty();
        } finally {
            app(TenantContext::class)->forget();
            if (! secondShardIsConfigured()) {
                DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
            }
            leaveSecondShard();
        }
    });
});

describe('review fixes (#526)', function (): void {
    beforeEach(function (): void {
        $this->order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(vagueOrder()));
    });

    it('needs inbox.conversations.reply as well: changing orders is not enough to write to the customer', function (): void {
        deliver($this->number, customerWrites(text: 'السلام عليكم', id: 'wamid.HI'));
        $user = User::factory()->create();
        $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Order editor', 'permissions' => ['orders.orders.view', 'orders.orders.update']]));
        WorkspaceMember::query()->create(['workspace_id' => $this->ws, 'user_id' => $user->id, 'role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);
        $headers = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Workspace-Id' => $this->ws];

        askAddress($headers, $this->order->id)->assertForbidden();
        inWs($this->ws, fn () => expect(AddressRequest::query()->count())->toBe(0)->and(textsSent())->toBe([]));
    });

    it('counts a template against the workspace\'s template-sends limit', function (): void {
        config(['trik.whatsapp.template_sends_per_minute' => 1]);
        inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['address_template_name' => 'address_request'])->assertOk();
        $second = inWs($this->ws, fn () => app(RecordOrder::class)->handle(vagueOrder('V-2')));

        askAddress($this->owner['headers'], $this->order->id)->assertCreated()->assertJsonPath('data.channel', 'template');
        askAddress($this->owner['headers'], $second->id, 'k-2')->assertStatus(429);
        inWs($this->ws, fn () => expect(AddressRequest::query()->count())->toBe(1));
    });

    it('sends a template, not a session message, when the number the customer wrote to is gone', function (): void {
        deliver($this->number, customerWrites(text: 'السلام عليكم', id: 'wamid.HI'));
        $other = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-2', ['api_key' => 'k']));
        inWs($this->ws, fn () => WhatsAppNumber::query()->whereKey($this->number->id)->update(['status' => 'disconnected']));
        inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['number_id' => $other->id, 'address_template_name' => 'address_request'])->assertOk();

        askAddress($this->owner['headers'], $this->order->id)->assertCreated()->assertJsonPath('data.channel', 'template');
    });

    it('routes a reply only within the workspace whose number received it', function (): void {
        inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['address_template_name' => 'address_request'])->assertOk();
        $mine = askAddress($this->owner['headers'], $this->order->id)->assertCreated()->json('data');

        $other = ownerWithWorkspace('Other Store');
        $otherNumber = inWs($other['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-9', ['api_key' => 'k']));
        inboxAs($other['headers'])->putJson('/v1/confirmation/settings', ['enabled' => true, 'template_name' => 'order_confirmation', 'address_template_name' => 'address_request'])->assertOk();
        $theirOrder = inWs($other['workspace'], fn () => app(RecordOrder::class)->handle(vagueOrder('O-1')));
        $theirs = askAddress($other['headers'], $theirOrder->id, 'k-o')->assertCreated()->json('data');

        deliver($this->number, customerWrites(text: '5 Makram Ebeid St, Nasr City, building 3', id: 'wamid.R1'));

        inWs($this->ws, fn () => expect(AddressRequest::query()->find($mine['id'])->status->value)->toBe('completed'));
        inWs($other['workspace'], function () use ($theirs, $theirOrder): void {
            expect(AddressRequest::query()->find($theirs['id'])->toApi())->toMatchArray(['status' => 'awaiting', 'replies' => 0])
                ->and(Order::query()->find($theirOrder->id)->address)->toMatchArray(['raw' => 'جنب الجامع'])
                ->and(Order::query()->find($theirOrder->id)->address_fixed_at)->toBeNull();
        });
        expect($otherNumber->id)->not->toBeEmpty();
    });

    it('gives a customer\'s reply to their newest open request when two orders wait', function (): void {
        inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['address_template_name' => 'address_request'])->assertOk();
        $older = askAddress($this->owner['headers'], $this->order->id)->assertCreated()->json('data');
        $this->travel(1)->seconds();
        $second = inWs($this->ws, fn () => app(RecordOrder::class)->handle(vagueOrder('V-2')));
        $newer = askAddress($this->owner['headers'], $second->id, 'k-2')->assertCreated()->json('data');

        deliver($this->number, customerWrites(text: '5 Makram Ebeid St, Nasr City, building 3', id: 'wamid.R1'));

        inWs($this->ws, fn () => expect(AddressRequest::query()->find($newer['id'])->status->value)->toBe('completed')
            ->and(AddressRequest::query()->find($older['id'])->toApi())->toMatchArray(['status' => 'awaiting', 'replies' => 0])
            ->and(Order::query()->find($this->order->id)->address_fixed_at)->toBeNull());
    });

    it('does not answer a stop word with a follow-up', function (): void {
        deliver($this->number, customerWrites(text: 'السلام عليكم', id: 'wamid.HI'));
        askAddress($this->owner['headers'], $this->order->id)->assertCreated();

        deliver($this->number, customerWrites(text: 'STOP', id: 'wamid.STOP'));

        inWs($this->ws, fn () => expect(AddressRequest::query()->sole()->toApi())->toMatchArray(['status' => 'awaiting', 'replies' => 0])
            ->and(textsSent())->toHaveCount(1));
    });
});
