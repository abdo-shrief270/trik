<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

function chatOrderBody(array $extra = []): array
{
    return ['items' => [['title' => 'فستان صيفي', 'variant' => 'M', 'quantity' => 2, 'unit_price' => 45000]], 'shipping' => 5000, ...$extra];
}

function postChatOrder(array $headers, string $conversation, array $body, string $key = 'co-1')
{
    return inboxAs([...$headers, 'Idempotency-Key' => $key])->postJson("/v1/inbox/conversations/{$conversation}/orders", $body);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    deliver($this->number, customerWrites());
    $this->conversation = inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');
});

it('starts the form from the contact, and reuses the address the customer gave last time', function (): void {
    inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$this->conversation}/order-draft")->assertOk()
        ->assertJsonPath('data.customer_name', 'Mona')
        ->assertJsonPath('data.customer_phone', '201012345678')
        ->assertJsonPath('data.address', null);

    // an earlier order whose address was captured in chat / fixed by a person
    inWs($this->ws, function (): void {
        $old = app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, 'OLD-1', '#OLD-1', '01012345678', 'Mona Adel', new Address(raw: 'جنب الجامع'),
            [new OrderItemInput('حزام', 1, 15000)], now()->subDays(3)));
        app(ManageOrder::class)->fixAddress($old, new Address(governorate: Governorate::Giza, area: 'الدقي', street: 'شارع التحرير', building: '12'), null);
    });

    inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$this->conversation}/order-draft")->assertOk()
        ->assertJsonPath('data.address_source', 'fixed')
        ->assertJsonPath('data.address.governorate', 'GZ')
        ->assertJsonPath('data.address.street', 'شارع التحرير')
        ->assertJsonPath('data.address.order_number', '#OLD-1');

    $res = postChatOrder($this->owner['headers'], $this->conversation, chatOrderBody())->assertCreated();
    $res->assertJsonPath('data.source', 'chat')
        ->assertJsonPath('data.number', '1001')
        ->assertJsonPath('data.customer.name', 'Mona')
        ->assertJsonPath('data.customer.phone', '201012345678')
        ->assertJsonPath('data.address.governorate', 'GZ')
        ->assertJsonPath('data.address.area', 'الدقي')
        ->assertJsonPath('data.conversation_id', $this->conversation)
        ->assertJsonPath('data.total.amount', 2 * 45000 + 5000)
        ->assertJsonPath('data.change_request', null)
        ->assertJsonPath('meta.prefilled', ['customer_name', 'address']);

    $id = $res->json('data.id');
    inWs($this->ws, fn () => expect(DB::table('orders_events')->where('order_id', $id)->where('type', 'created')->value('data'))->toContain($this->conversation));
    // on the order card of the conversation, and pushed to open inboxes
    inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$this->conversation}/orders")->assertOk()->assertJsonPath('data.0.id', $id);
    expect(collect($this->realtime->sent)->where('data.type', 'order.updated')->pluck('data.id'))->toContain($id);
});

it('takes the agent\'s name and address over the draft, and needs a fix when there is none', function (): void {
    $res = postChatOrder($this->owner['headers'], $this->conversation, chatOrderBody(['customer_name' => 'منى عادل']))->assertCreated();
    $res->assertJsonPath('data.customer.name', 'منى عادل')->assertJsonPath('data.next_action', 'fix_address')->assertJsonPath('meta.prefilled', []);

    postChatOrder($this->owner['headers'], $this->conversation, chatOrderBody([
        'address' => ['governorate' => 'C', 'area' => 'مدينة نصر', 'street' => 'عباس العقاد', 'building' => '5'],
    ]), 'co-2')->assertCreated()->assertJsonPath('data.address.governorate', 'C')->assertJsonPath('data.number', '1002')->assertJsonPath('meta.prefilled', ['customer_name']);
});

it('validates, needs an Idempotency-Key, and replays the same answer for the same key', function (): void {
    postChatOrder($this->owner['headers'], $this->conversation, ['items' => []])->assertUnprocessable();
    postChatOrder($this->owner['headers'], $this->conversation, chatOrderBody(['discount' => 999999999]), 'co-x')->assertUnprocessable();
    inboxAs($this->owner['headers'])->postJson("/v1/inbox/conversations/{$this->conversation}/orders", chatOrderBody())->assertStatus(400);

    $first = postChatOrder($this->owner['headers'], $this->conversation, chatOrderBody(), 'same')->assertCreated()->json('data.id');
    expect(postChatOrder($this->owner['headers'], $this->conversation, chatOrderBody(), 'same')->json('data.id'))->toBe($first);
    inWs($this->ws, fn () => expect(Order::query()->count())->toBe(1));
});

it('refuses other workspaces\' conversations and people who cannot create orders', function (): void {
    $other = ownerWithWorkspace('Other Store');
    postChatOrder($other['headers'], $this->conversation, chatOrderBody())->assertNotFound();
    inboxAs($other['headers'])->getJson("/v1/inbox/conversations/{$this->conversation}/order-draft")->assertNotFound();

    $viewer = User::factory()->create();
    $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Viewer', 'permissions' => ['orders.orders.view', 'inbox.conversations.view']]));
    WorkspaceMember::query()->create(['workspace_id' => $this->ws, 'user_id' => $viewer->id, 'role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);
    $headers = ['Authorization' => 'Bearer '.$viewer->createToken('t')->plainTextToken, 'X-Workspace-Id' => $this->ws];
    postChatOrder($headers, $this->conversation, chatOrderBody())->assertForbidden();
    inboxAs($headers)->getJson("/v1/inbox/conversations/{$this->conversation}/order-draft")->assertForbidden();

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    postChatOrder($agent['headers'], $this->conversation, chatOrderBody(), 'agent-1')->assertCreated();
    inWs($this->ws, fn () => expect(Order::query()->count())->toBe(1));
});

it('creates the order on the workspace\'s own shard', function (): void {
    useSecondShard();
    config(['shards.placement' => 2]);
    try {
        $owner = User::factory()->create();
        $ws = app(CreateWorkspace::class)->handle('Shard Two', $owner->id, app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id)->id;
        expect(shardOf($ws)->getName())->toBe('shard_2');
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws];
        $number = inWs($ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-S2', ['api_key' => 'k']));
        deliver($number, customerWrites(pnid: 'PNID-S2', id: 'wamid.S2'));
        $conversation = inboxAs($headers)->getJson('/v1/inbox/conversations')->json('data.0.id');

        $id = postChatOrder($headers, $conversation, chatOrderBody(), 's2')->assertCreated()->assertJsonPath('data.conversation_id', $conversation)->json('data.id');
        expect(inWs($ws, fn (): bool => shardOf($ws)->table('orders_orders')->where('id', $id)->exists()))->toBeTrue()
            ->and(DB::connection('pgsql')->table('orders_orders')->where('id', $id)->exists())->toBeFalse();
        postChatOrder($this->owner['headers'], $conversation, chatOrderBody(), 's2-x')->assertNotFound();
    } finally {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    }
});
