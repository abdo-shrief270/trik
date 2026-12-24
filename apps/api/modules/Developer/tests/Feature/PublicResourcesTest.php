<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Orders\Application\RecordOrder;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/DeveloperHelpers.php';

/** Every public route with the scope it needs: [method, path, scope]. */
function devRoutes(string $contact, string $conversation, string $order, string $campaign): array
{
    return [
        ['GET', 'contacts', 'contacts:read'], ['GET', "contacts/{$contact}", 'contacts:read'],
        ['POST', 'contacts', 'contacts:write'], ['PATCH', "contacts/{$contact}", 'contacts:write'],
        ['GET', 'conversations', 'conversations:read'], ['GET', "conversations/{$conversation}", 'conversations:read'],
        ['GET', "conversations/{$conversation}/messages", 'messages:read'],
        ['POST', "conversations/{$conversation}/assign", 'conversations:write'], ['POST', "conversations/{$conversation}/close", 'conversations:write'],
        ['GET', 'orders', 'orders:read'], ['GET', "orders/{$order}", 'orders:read'],
        ['POST', 'orders', 'orders:write'], ['PATCH', "orders/{$order}", 'orders:write'], ['POST', "orders/{$order}/cancel", 'orders:write'],
        ['GET', 'templates', 'templates:read'],
        ['GET', 'campaigns', 'campaigns:read'], ['GET', "campaigns/{$campaign}", 'campaigns:read'], ['POST', "campaigns/{$campaign}/start", 'campaigns:write'],
        ['GET', 'reports/dashboard', 'reports:read'], ['GET', 'reports/funnel', 'reports:read'],
        ['GET', 'hooks', 'webhooks:read'], ['POST', 'hooks', 'webhooks:write'], ['DELETE', 'hooks/'.Str::uuid(), 'webhooks:write'],
        ['POST', 'messages', 'messages:write'], ['POST', 'otp', 'otp:write'], ['POST', 'otp/'.Str::uuid().'/verify', 'otp:write'],
    ];
}

beforeEach(function (): void {
    devSetUp();
    config(['trik.features.campaigns' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app(FakeWhatsApp::class)->templates['order_update'] = new Template('order_update', 'ar', 'APPROVED', 'UTILITY', [['type' => 'BODY', 'text' => 'Order {{1}}']]);
    app(FakeWhatsApp::class)->templates['summer_sale'] = new Template('summer_sale', 'ar', 'APPROVED', 'MARKETING', [['type' => 'BODY', 'text' => 'Sale!']]);
    $this->owner = ownerWithWorkspace('Nile Gadgets');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-P1', ['api_key' => 'k']));
    deliver($this->number, customerWrites(text: 'عايز أطلب', id: 'wamid.'.Str::random(8), pnid: 'PNID-P1'));
    $this->order = inWs($this->ws, fn (): string => app(RecordOrder::class)->handle(powerupOrder('P-1', '01012345678'))->id);
    $this->contact = (string) inWs($this->ws, fn () => DB::table('contacts_contacts')->value('id'));
    $this->conversation = (string) inWs($this->ws, fn () => DB::table('inbox_conversations')->value('id'));
    $this->campaign = (string) inboxAs($this->owner['headers'])->postJson('/v1/campaigns', ['name' => 'Winter', 'number_id' => $this->number->id, 'template' => ['name' => 'summer_sale', 'language' => 'ar']])
        ->assertCreated()->json('data.id');
});

it('checks the scope on every public route (the matrix)', function (): void {
    [, $none] = devKey($this->owner, ['reports:read']);
    foreach (devRoutes($this->contact, $this->conversation, $this->order, $this->campaign) as [$method, $path, $scope]) {
        if ($scope === 'reports:read') {
            continue;
        }
        devApi($none, $method, $path, [], ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden()->assertJsonPath('scope', $scope);
    }
    [, $all] = devKey($this->owner, array_values(array_unique(array_column(devRoutes($this->contact, $this->conversation, $this->order, $this->campaign), 2))));
    foreach (devRoutes($this->contact, $this->conversation, $this->order, $this->campaign) as [$method, $path]) {
        $status = devApi($all, $method, $path, [], ['Idempotency-Key' => (string) Str::uuid()])->status();
        expect($status)->not->toBeIn([401, 403, 500], "{$method} {$path}");
    }
});

it('never shows another workspace\'s records', function (): void {
    $other = ownerWithWorkspace('Other');
    [, $key] = devKey($other, ['contacts:read', 'contacts:write', 'conversations:read', 'conversations:write', 'messages:read', 'orders:read', 'orders:write', 'campaigns:read', 'campaigns:write']);
    foreach (devRoutes($this->contact, $this->conversation, $this->order, $this->campaign) as [$method, $path]) {
        if (! preg_match('/[0-9a-f]{8}-/', $path) || str_starts_with($path, 'hooks/') || str_starts_with($path, 'otp/')) {
            continue;
        }
        devApi($key, $method, $path, ['name' => 'x', 'reason' => 'x', 'assignee_id' => null], ['Idempotency-Key' => (string) Str::uuid()])->assertNotFound();
    }
    devApi($key, 'GET', 'contacts')->assertOk()->assertJsonCount(0, 'data');
    devApi($key, 'GET', 'orders')->assertOk()->assertJsonCount(0, 'data');
    devApi($key, 'GET', 'conversations')->assertOk()->assertJsonCount(0, 'data');
    devApi($key, 'GET', 'contacts/not-a-uuid')->assertNotFound();
});

it('lists and reads contacts, masks phones without contacts.pii, creates and updates them', function (): void {
    [, $masked] = devKey($this->owner, ['contacts:read', 'contacts:write']);
    [, $pii] = devKey($this->owner, ['contacts:read', 'contacts.pii']);
    devApi($masked, 'GET', 'contacts')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.phone', fn (string $p): bool => ! str_contains($p, '12345678'))
        ->assertJsonStructure(['data', 'meta' => ['next_cursor', 'per_page']]);
    devApi($pii, 'GET', 'contacts?phone=%2B201012345678')->assertOk()->assertJsonPath('data.0.phone', '201012345678');
    devApi($pii, 'GET', 'contacts?workspace_id=x')->assertUnprocessable()->assertJsonPath('code', 'unknown-fields');

    devApi($masked, 'POST', 'contacts', ['phone' => '+201099999999', 'name' => 'Sara'])->assertStatus(400);
    $created = devApi($masked, 'POST', 'contacts', ['phone' => '+201099999999', 'name' => 'Sara', 'email' => 'SARA@example.com'], ['Idempotency-Key' => 'c-1'])->assertCreated()->json('data');
    devApi($masked, 'POST', 'contacts', ['phone' => '01099999999', 'language' => 'en'], ['Idempotency-Key' => 'c-2'])->assertOk()->assertJsonPath('data.id', $created['id'])->assertJsonPath('data.language', 'en');
    devApi($masked, 'POST', 'contacts', ['phone' => '+201088888888', 'blocked_at' => now()], ['Idempotency-Key' => 'c-3'])->assertUnprocessable();
    devApi($masked, 'PATCH', "contacts/{$created['id']}", ['name' => 'Sara Ali'])->assertOk()->assertJsonPath('data.name', 'Sara Ali');
    expect(inWs($this->ws, fn () => DB::table('contacts_contacts')->where('id', $created['id'])->value('email')))->toBe('sara@example.com');
});

it('reads conversations and their messages, assigns and closes them', function (): void {
    [, $key] = devKey($this->owner, ['conversations:read', 'conversations:write', 'messages:read']);
    devApi($key, 'GET', 'conversations?status=open')->assertOk()->assertJsonPath('data.0.id', $this->conversation)->assertJsonPath('data.0.window_open', true);
    devApi($key, 'GET', "conversations/{$this->conversation}/messages")->assertOk()->assertJsonPath('data.0.content.text', 'عايز أطلب');

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    devApi($key, 'POST', "conversations/{$this->conversation}/assign", ['assignee_id' => $agent['user']->id])->assertOk()->assertJsonPath('data.assignee_id', $agent['user']->id);
    devApi($key, 'POST', "conversations/{$this->conversation}/assign", ['assignee_id' => ownerWithWorkspace('Stranger')['user']->id])->assertUnprocessable()->assertJsonPath('code', 'assignee-cannot-view');
    devApi($key, 'POST', "conversations/{$this->conversation}/close")->assertOk()->assertJsonPath('data.status', 'closed');
    devApi($key, 'GET', 'conversations?status=open')->assertOk()->assertJsonCount(0, 'data');
});

it('creates, reads, fixes and cancels orders within the order rules', function (): void {
    [, $key] = devKey($this->owner, ['orders:read', 'orders:write']);
    devApi($key, 'GET', 'orders?status=new')->assertOk()->assertJsonPath('data.0.id', $this->order);
    devApi($key, 'GET', "orders/{$this->order}")->assertOk()->assertJsonPath('data.items.0.quantity', 1)->assertJsonPath('data.total', 95000);

    $body = ['customer' => ['phone' => '+201077777777', 'name' => 'Omar'], 'items' => [['title' => 'Shirt', 'quantity' => 2, 'unit_price' => 25000]], 'shipping' => 5000,
        'address' => ['line1' => '5 Nile St', 'city' => 'Cairo']];
    $made = devApi($key, 'POST', 'orders', $body, ['Idempotency-Key' => 'o-1'])->assertCreated()->assertJsonPath('data.total', 55000)->json('data');
    devApi($key, 'POST', 'orders', $body, ['Idempotency-Key' => 'o-1'])->assertCreated()->assertJsonPath('data.id', $made['id']);
    devApi($key, 'POST', 'orders', [...$body, 'status' => 'delivered'], ['Idempotency-Key' => 'o-2'])->assertUnprocessable()->assertJsonPath('code', 'unknown-fields');
    devApi($key, 'PATCH', "orders/{$made['id']}", ['note' => 'Call after 5'])->assertOk();
    devApi($key, 'POST', "orders/{$made['id']}/cancel", ['reason' => 'Customer changed their mind'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    devApi($key, 'POST', "orders/{$made['id']}/cancel", [])->assertConflict()->assertJsonPath('code', 'invalid-transition');

    // a Gulf shop's order is in its own currency, for a sandbox key too
    app(WorkspaceLocale::class)->update($this->ws, ['currency' => 'KWD'], null);
    devApi($key, 'POST', 'orders', $body, ['Idempotency-Key' => 'o-3'])->assertCreated()->assertJsonPath('data.currency', 'KWD');
    [, $test] = devKey($this->owner, ['orders:write'], ['mode' => 'test']);
    devApi($test, 'POST', 'orders', $body, ['Idempotency-Key' => 'o-4'])->assertCreated()->assertJsonPath('data.currency', 'KWD');
});

it('lists templates, campaigns and reports, and starts a draft campaign', function (): void {
    [, $key] = devKey($this->owner, ['templates:read', 'campaigns:read', 'campaigns:write', 'reports:read']);
    devApi($key, 'GET', 'templates?status=approved')->assertOk()->assertJsonPath('meta.number_id', $this->number->id)->assertJsonFragment(['name' => 'order_update']);
    devApi($key, 'GET', 'campaigns')->assertOk()->assertJsonPath('data.0.id', $this->campaign)->assertJsonPath('data.0.status', 'draft');
    devApi($key, 'GET', 'reports/dashboard')->assertOk();
    devApi($key, 'GET', 'reports/funnel?from=2026-12-01&to=2026-12-31')->assertOk();

    inWs($this->ws, fn () => app(ContactConsents::class)->grantPhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::CsvImport, null, true));
    [, $test] = devKey($this->owner, ['campaigns:write'], ['mode' => 'test']);
    devApi($test, 'POST', "campaigns/{$this->campaign}/start")->assertAccepted()->assertJsonPath('data.sandbox', true);
    devApi($key, 'POST', "campaigns/{$this->campaign}/start", ['schedule_at' => now()->addDay()->toIso8601String()])->assertAccepted()->assertJsonPath('data.status', 'scheduled');
    devApi($key, 'POST', "campaigns/{$this->campaign}/start")->assertConflict()->assertJsonPath('code', 'campaign-state');
});

it('sends webhooks for changes made through the public API', function (): void {
    Http::fake(fn () => Http::response('', 200));
    inboxAs($this->owner['headers'])->postJson('/v1/developer/webhooks', ['url' => 'https://hooks.dev.example/in', 'events' => ['conversation.closed', 'order.status_changed']])->assertCreated();
    [, $key] = devKey($this->owner, ['conversations:write', 'orders:write']);
    devApi($key, 'POST', "conversations/{$this->conversation}/close")->assertOk();
    devApi($key, 'POST', "orders/{$this->order}/cancel")->assertOk();
    expect(inWs($this->ws, fn () => DB::table('developer_webhook_deliveries')->orderBy('created_at')->pluck('event')->all()))->toBe(['conversation.closed', 'order.status_changed']);
});

it('never lets a key without contacts.pii test phone numbers', function (): void {
    [, $masked] = devKey($this->owner, ['contacts:read']);
    // an exact filter would unmask +2010••••5678 in 10,000 tries
    devApi($masked, 'GET', 'contacts?phone=%2B201012345678')->assertForbidden()->assertJsonPath('code', 'pii-required');
    // the sandbox's find-or-add answers the same for a customer and a stranger
    [, $test] = devKey($this->owner, ['contacts:write'], ['mode' => 'test']);
    $known = devApi($test, 'POST', 'contacts', ['phone' => '+201012345678'], ['Idempotency-Key' => 'k-1'])->assertCreated()->json('data');
    $stranger = devApi($test, 'POST', 'contacts', ['phone' => '+201066666666'], ['Idempotency-Key' => 'k-2'])->assertCreated()->json('data');
    expect(array_keys($known))->toBe(array_keys($stranger))->and($known['id'])->toBeNull()->and($known['phone'])->not->toContain('12345678');
});

it('answers 404 where the resource\'s own feature is off', function (): void {
    [, $key] = devKey($this->owner, ['campaigns:read', 'campaigns:write', 'reports:read', 'orders:read', 'contacts:read', 'conversations:read']);
    config(['trik.features.campaigns' => 'none', 'trik.features.reports' => 'none', 'trik.features.orders' => 'none', 'trik.features.contacts' => 'none', 'trik.features.inbox' => 'none']);
    foreach (['campaigns', "campaigns/{$this->campaign}", 'reports/dashboard', 'orders', 'contacts', 'conversations'] as $path) {
        devApi($key, 'GET', $path)->assertNotFound();
    }
    devApi($key, 'POST', "campaigns/{$this->campaign}/start")->assertNotFound();
    expect(inWs($this->ws, fn () => DB::table('campaigns_campaigns')->where('id', $this->campaign)->value('status')))->toBe('draft');
});
