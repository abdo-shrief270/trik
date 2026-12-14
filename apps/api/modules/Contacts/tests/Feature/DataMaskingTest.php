<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/*
 * Data masking (#85): without contacts.pii.view a customer's phone is masked in every API response that carries it.
 * Owners, admins, supervisors, agents and confirmation agents keep seeing full numbers; read-only and marketers see
 * them masked (and custom roles unless they grant it).
 */
const PII_MASKED = '+2010••••5678';
const PII_CLEAR = '201012345678';

function maskAs(array $member): TestCase
{
    app('auth')->forgetGuards();
    app(PermissionGate::class)->forget();

    return test()->flushHeaders()->withHeaders($member['headers']);
}

/** @param list<string> $permissions */
function maskCustomMember(string $ws, array $permissions): array
{
    $role = inWs($ws, fn () => CustomRole::query()->create(['name' => 'Orders '.count($permissions), 'permissions' => $permissions]));
    $user = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $ws, 'user_id' => $user->id, 'role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);

    return ['user' => $user, 'headers' => ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws]];
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    config(['trik.features.campaigns' => 'all']);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    deliver($this->number, customerWrites(from: PII_CLEAR));
    $this->conversation = maskAs($this->owner)->getJson('/v1/inbox/conversations')->json('data.0');
    $this->order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, 'M-1', '#1', '01012345678', 'Mona', new Address(raw: '12 شارع التحرير'), [new OrderItemInput('فستان', 1, 45000)], now())));
});

afterEach(fn () => app(TenantContext::class)->forget());

it('masks phones for read-only and marketers on every endpoint that returns one', function (WorkspaceRole $role, array $paths): void {
    $member = teammate($this->ws, $role);
    $contact = $this->conversation['contact']['id'];
    $urls = [
        'inbox list' => ['/v1/inbox/conversations', 'data.0.contact.phone'],
        'conversation' => ["/v1/inbox/conversations/{$this->conversation['id']}", 'data.contact.phone'],
        'chat messages' => ["/v1/inbox/conversations/{$this->conversation['id']}/messages", 'data.0.contact_phone'],
        'message log' => ["/v1/whatsapp/numbers/{$this->number->id}/messages", 'data.0.contact_phone'],
        'contacts' => ['/v1/contacts', 'data.0.phone'],
        'consent' => ["/v1/contacts/{$contact}/consent", 'data.contact.phone'],
        'orders' => ['/v1/orders', 'data.0.customer.phone'],
        'order' => ["/v1/orders/{$this->order->id}", 'data.customer.phone'],
        'order card' => ["/v1/inbox/conversations/{$this->conversation['id']}/orders", 'data.0.customer.phone'],
    ];

    foreach ($paths as $name) {
        [$url, $field] = $urls[$name];
        expect(maskAs($member)->getJson($url)->assertOk()->json($field))->toBe(PII_MASKED, "{$role->value}: {$name}")
            ->and(maskAs($this->owner)->getJson($url)->assertOk()->json($field))->toBe(PII_CLEAR, "owner: {$name}");
    }
})->with([
    'read-only' => [WorkspaceRole::ReadOnly, ['inbox list', 'conversation', 'chat messages', 'message log', 'contacts', 'consent', 'orders', 'order', 'order card']],
    'marketer' => [WorkspaceRole::Marketer, ['contacts', 'consent', 'orders', 'order']],
]);

it('keeps full numbers for the roles that call and confirm customers', function (WorkspaceRole $role): void {
    $member = teammate($this->ws, $role);

    expect(maskAs($member)->getJson('/v1/inbox/conversations')->json('data.0.contact.phone'))->toBe(PII_CLEAR)
        ->and(maskAs($member)->getJson('/v1/orders')->json('data.0.customer.phone'))->toBe(PII_CLEAR)
        ->and(maskAs($member)->getJson('/v1/orders/board')->assertOk()->getContent())->not->toContain('••••');
})->with([WorkspaceRole::Admin, WorkspaceRole::Supervisor, WorkspaceRole::Agent, WorkspaceRole::ConfirmationAgent]);

it('masks the order draft and the board for a custom role without the permission, and shows them once granted', function (): void {
    $base = ['inbox.conversations.view', 'orders.orders.view', 'orders.orders.create'];
    $masked = maskCustomMember($this->ws, $base);
    $clear = maskCustomMember($this->ws, [...$base, 'contacts.pii.view']);
    $draft = "/v1/inbox/conversations/{$this->conversation['id']}/order-draft";

    expect(maskAs($masked)->getJson($draft)->assertOk()->json('data.customer_phone'))->toBe(PII_MASKED)
        ->and(maskAs($masked)->getJson('/v1/orders/board')->assertOk()->getContent())->toContain(json_encode(PII_MASKED))->not->toContain(PII_CLEAR)
        ->and(maskAs($clear)->getJson($draft)->json('data.customer_phone'))->toBe(PII_CLEAR)
        ->and(maskAs($masked)->getJson('/v1/workspace/permissions')->json('data.permissions'))->not->toContain('contacts.pii.view');
});

it('creates the order with the real number even when the person sees it masked', function (): void {
    $member = maskCustomMember($this->ws, ['inbox.conversations.view', 'orders.orders.view', 'orders.orders.create']);

    $order = maskAs([...$member, 'headers' => [...$member['headers'], 'Idempotency-Key' => 'o-1']])
        ->postJson("/v1/inbox/conversations/{$this->conversation['id']}/orders", ['items' => [['title' => 'فستان', 'quantity' => 1, 'unit_price' => 45000]]])
        ->assertCreated()->json('data');

    expect($order['customer']['phone'])->toBe(PII_MASKED)
        ->and(maskAs($this->owner)->getJson("/v1/orders/{$order['id']}")->json('data.customer.phone'))->toBe(PII_CLEAR);
});

it('keeps phone search to people who see phones: a prefix search would unmask a number digit by digit', function (WorkspaceRole $role, bool $inbox): void {
    $member = teammate($this->ws, $role);

    // walking the hidden digits (2010 1…, 2010 2…) or checking whether a number is a customer: refused, not answered
    maskAs($member)->getJson('/v1/contacts?phone=20101')->assertForbidden()->assertJsonPath('code', 'pii-required');
    maskAs($member)->getJson('/v1/orders?phone=01012345678')->assertForbidden()->assertJsonPath('code', 'pii-required');
    if ($inbox) {
        // the inbox search matches names (and message text) only for them
        expect(maskAs($member)->getJson('/v1/inbox/conversations?q=01012345678')->assertOk()->json('data'))->toBe([]);
    }

    expect(maskAs($this->owner)->getJson('/v1/contacts?phone=20101')->assertOk()->json('data.0.phone'))->toBe(PII_CLEAR)
        ->and(maskAs($this->owner)->getJson('/v1/orders?phone=01012345678')->assertOk()->json('data.0.customer.phone'))->toBe(PII_CLEAR)
        ->and(maskAs($this->owner)->getJson('/v1/inbox/conversations?q=01012345678')->assertOk()->json('data.0.contact.phone'))->toBe(PII_CLEAR)
        ->and(maskAs(teammate($this->ws, WorkspaceRole::ConfirmationAgent))->getJson('/v1/orders?phone=01012345678')->assertOk()->json('data.0.customer.phone'))->toBe(PII_CLEAR);
})->with([
    'read-only' => [WorkspaceRole::ReadOnly, true],
    'marketer' => [WorkspaceRole::Marketer, false],
]);
