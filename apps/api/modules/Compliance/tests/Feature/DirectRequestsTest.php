<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Compliance\Application\Jobs\ProcessPrivacyRequest;
use Modules\Compliance\Infrastructure\Models\PrivacyRequest;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

function directRequest(array $headers, array $body, ?string $key = null): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid()])->postJson('/v1/compliance/requests', $body);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->inbox = inboxWithConversation('Mona Store', '201012345678'); // Mona wrote on WhatsApp
    $this->ws = $this->inbox['workspace'];
    $this->headers = $this->inbox['headers'];
    inboxAs([...$this->headers, 'Idempotency-Key' => 'n-1'])->postJson("/v1/inbox/conversations/{$this->inbox['conversation']}/notes", ['body' => 'منى تفضل التوصيل مساء'])->assertCreated();
    inboxAs([...$this->headers, 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/orders', [
        'customer_phone' => '01012345678', 'customer_name' => 'منى عادل', 'items' => [['title' => 'فستان', 'quantity' => 1, 'unit_price' => 90000]],
    ])->assertCreated();
    // another customer, untouched by everything below
    deliver($this->inbox['number'], customerWrites(from: '201098765432', id: 'wamid.other', pnid: $this->inbox['number']->external_id));
});

it("exports a verified customer's data across modules, once, with a deadline", function (): void {
    $res = directRequest($this->headers, ['kind' => 'data_request', 'phone' => '01012345678', 'verification' => ['method' => 'whatsapp_chat']])
        ->assertCreated()->assertJsonPath('data.origin', 'direct')->assertJsonPath('data.verification_method', 'whatsapp_chat')
        ->assertJsonPath('data.requested_by', $this->inbox['user']->id)->assertJsonPath('data.overdue', false);
    $id = $res->json('data.id');
    expect(now()->diffInDays($res->json('data.due_at')))->toBeGreaterThan(29.0);

    // processed (the sync queue): one bundle, the other customer absent
    inboxAs($this->headers)->getJson('/v1/compliance/requests')->assertOk()->assertJsonPath('data.0.status', 'done')->assertJsonPath('meta.overdue', 0);
    $export = inboxAs($this->headers)->getJson("/v1/compliance/requests/{$id}/export")->assertOk()->json('data');
    expect($export['contacts'][0]['phone'])->toBe('201012345678')
        ->and($export['orders'])->toHaveCount(1)
        ->and($export['messages']['conversation_messages'])->not->toBeEmpty()
        ->and(collect($export['messages']['conversation_messages'])->pluck('phone')->unique()->all())->toBe(['201012345678'])
        ->and($export['conversations'][0]['notes'][0]['text'])->toBe('منى تفضل التوصيل مساء');

    // the same request again while it is open returns it (a double submit); once done, a new one is a new request
    Queue::fake([ProcessPrivacyRequest::class]);
    $open = directRequest($this->headers, ['kind' => 'data_request', 'phone' => '01098765432', 'verification' => ['method' => 'whatsapp_chat']])->assertCreated()->json('data.id');
    directRequest($this->headers, ['kind' => 'data_request', 'phone' => '+20 109 876 5432', 'verification' => ['method' => 'whatsapp_chat']])
        ->assertOk()->assertJsonPath('data.id', $open);
    directRequest($this->headers, ['kind' => 'data_request', 'phone' => '01012345678', 'verification' => ['method' => 'whatsapp_chat']])
        ->assertCreated()->assertJsonPath('data.id', fn (string $new): bool => $new !== $id);
});

it('erases a customer across modules, keeping the books', function (): void {
    inWs($this->ws, fn () => DB::table('developer_otp_codes')->insert([
        ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'phone' => '201012345678', 'code_hash' => str_repeat('a', 64), 'channel' => 'whatsapp', 'max_attempts' => 5, 'expires_at' => now()->addMinutes(5)],
        ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'phone' => '201098765432', 'code_hash' => str_repeat('b', 64), 'channel' => 'whatsapp', 'max_attempts' => 5, 'expires_at' => now()->addMinutes(5)],
    ]));
    directRequest($this->headers, ['kind' => 'customer_erase', 'phone' => '01012345678', 'verification' => ['method' => 'email', 'reference' => 'Email from mona@ on 12 Dec, matching the order']])
        ->assertCreated();

    inWs($this->ws, function (): void {
        $order = Order::query()->sole();
        $request = PrivacyRequest::query()->sole();
        expect($request->status)->toBe('done')
            ->and($request->subject)->toBe(['done' => true])
            ->and($request->getAttribute('subject_hash'))->toBeNull()
            ->and(Contact::query()->where('phone', '201012345678')->exists())->toBeFalse()
            ->and(Contact::query()->where('phone', '201098765432')->exists())->toBeTrue()
            ->and(DB::table('whatsapp_messages')->where('contact_phone', '201012345678')->count())->toBe(0)
            ->and(DB::table('whatsapp_messages')->where('contact_phone', '201098765432')->count())->toBe(1)
            ->and(DB::table('inbox_notes')->count())->toBe(0)
            ->and(DB::table('developer_otp_codes')->pluck('phone')->all())->toBe(['201098765432'])
            ->and(DB::table('inbox_conversations')->count())->toBe(1)
            // the order stays for the books, anonymised, on the erased-customer placeholder
            ->and([$order->customer_name, $order->customer_phone, $order->total])->toBe([null, '', 90000])
            ->and(Contact::query()->whereKey($order->contact_id)->value('phone'))->toBe('0');
    });
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('action', 'like', 'compliance.%')->orderBy('created_at')->orderBy('id')->pluck('action')->all()))
        ->toBe(['compliance.request_received', 'compliance.data_redacted']);
});

it('verifies the requester, validates, and is for owners and admins only', function (): void {
    // a number that never wrote: verify another way, and say how
    directRequest($this->headers, ['kind' => 'customer_erase', 'phone' => '01055555555', 'verification' => ['method' => 'whatsapp_chat']])
        ->assertUnprocessable()->assertJsonPath('code', 'requester-not-verified');
    directRequest($this->headers, ['kind' => 'customer_erase', 'phone' => '01055555555', 'verification' => ['method' => 'document']])
        ->assertUnprocessable()->assertJsonValidationErrors(['verification.reference']);
    directRequest($this->headers, ['kind' => 'shop_redact', 'phone' => '01055555555', 'verification' => ['method' => 'in_person', 'reference' => 'At the shop, ID seen']])->assertUnprocessable();
    directRequest($this->headers, ['kind' => 'data_request', 'phone' => 'abc', 'verification' => ['method' => 'in_person', 'reference' => 'At the shop, ID seen']])->assertUnprocessable();
    directRequest($this->headers, ['kind' => 'data_request', 'phone' => '01055555555', 'verification' => ['method' => 'in_person', 'checked' => 'forged']])->assertUnprocessable();
    inboxAs($this->headers)->postJson('/v1/compliance/requests', ['kind' => 'data_request', 'phone' => '01055555555', 'verification' => ['method' => 'in_person', 'reference' => 'At the shop, ID seen']])->assertStatus(400);

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    directRequest($agent['headers'], ['kind' => 'customer_erase', 'phone' => '01012345678', 'verification' => ['method' => 'whatsapp_chat']])->assertForbidden();
    $admin = teammate($this->ws, WorkspaceRole::Admin);
    directRequest($admin['headers'], ['kind' => 'data_request', 'phone' => '01055555555', 'verification' => ['method' => 'in_person', 'reference' => 'At the shop, ID seen']])->assertCreated();

    config(['trik.features.data_requests' => 'none']);
    directRequest($this->headers, ['kind' => 'data_request', 'phone' => '01055555555', 'verification' => ['method' => 'in_person', 'reference' => 'At the shop, ID seen']])->assertNotFound();
});

it('counts requests past their deadline', function (): void {
    directRequest($this->headers, ['kind' => 'data_request', 'phone' => '01055555555', 'verification' => ['method' => 'in_person', 'reference' => 'At the shop, ID seen']])->assertCreated();
    inWs($this->ws, fn () => PrivacyRequest::query()->update(['status' => 'pending', 'due_at' => now()->subDay()]));
    inboxAs($this->headers)->getJson('/v1/compliance/requests')->assertOk()->assertJsonPath('meta.overdue', 1)->assertJsonPath('data.0.overdue', true);
    // verification details stay encrypted at rest
    expect((string) inWs($this->ws, fn () => DB::table('compliance_requests')->value('verification')))->not->toContain('in_person');
});

it("stays in its workspace: another seller's chat neither verifies nor is erased", function (): void {
    // the same person also buys from another seller, and wrote to them only
    $other = inboxWithConversation('Other Store', '201077777777');
    inboxWithConversation('Third Store', '201012345678');

    // a chat with another seller doesn't verify a request here
    directRequest($this->headers, ['kind' => 'customer_erase', 'phone' => '01077777777', 'verification' => ['method' => 'whatsapp_chat']])
        ->assertUnprocessable()->assertJsonPath('code', 'requester-not-verified');

    // erasing Mona here leaves her with the other seller who also has her
    $third = Catalog::table('workspaces')->where('name', 'Third Store')->value('id');
    directRequest($this->headers, ['kind' => 'customer_erase', 'phone' => '01012345678', 'verification' => ['method' => 'whatsapp_chat']])->assertCreated();
    expect(inWs($this->ws, fn () => Contact::query()->where('phone', '201012345678')->exists()))->toBeFalse()
        ->and(inWs($third, fn () => Contact::query()->where('phone', '201012345678')->exists()))->toBeTrue()
        ->and(inWs($third, fn () => DB::table('whatsapp_messages')->where('contact_phone', '201012345678')->count()))->toBe(1)
        ->and(inWs($other['workspace'], fn () => PrivacyRequest::query()->count()))->toBe(0);
});

it('erases every number of a merged customer, the merged rows and the merge record included', function (): void {
    [$mona, $other] = inWs($this->ws, fn () => [Contact::query()->where('phone', '201012345678')->value('id'), Contact::query()->where('phone', '201098765432')->value('id')]);
    inboxAs([...$this->headers, 'Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/contacts/{$mona}/merge", ['source_id' => $other])->assertCreated();

    directRequest($this->headers, ['kind' => 'customer_erase', 'phone' => '01012345678', 'verification' => ['method' => 'email', 'reference' => 'Email from mona@, both numbers are hers']])
        ->assertCreated();

    inWs($this->ws, function (): void {
        expect(Contact::withMerged()->whereIn('phone', ['201012345678', '201098765432'])->exists())->toBeFalse()
            ->and(DB::table('contacts_merges')->count())->toBe(0)
            ->and(DB::table('whatsapp_messages')->whereIn('contact_phone', ['201012345678', '201098765432'])->count())->toBe(0);
    });
});
