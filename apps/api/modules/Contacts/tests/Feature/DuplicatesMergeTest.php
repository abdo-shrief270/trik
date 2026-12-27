<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\Duplicates;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

/** Duplicate customers (#273) and merging their conversations across numbers (#236). */
beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->rt = new RecordingRealtime;
    app()->instance(Realtime::class, $this->rt);
    $this->inbox = inboxWithConversation(from: '201012345678');
    $this->ws = $this->inbox['workspace'];
    $this->h = $this->inbox['headers'];
    // the same customer writes from her second number
    deliver($this->inbox['number'], customerWrites(from: '201155556666', text: 'second phone', id: 'wamid.'.Str::random(10), pnid: $this->inbox['number']->external_id));
    $this->target = (string) inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', '201012345678')->value('id'));
    $this->source = (string) inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', '201155556666')->value('id'));
    $this->sourceConversation = (string) inWs($this->ws, fn () => DB::table('inbox_conversations')->where('contact_id', $this->source)->value('id'));
});

function mergeOrder(string $ws, string $phone): string
{
    return (string) inWs($ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, (string) Str::uuid(), '#'.random_int(1000, 99999), $phone, 'Mona',
        new Address(raw: '12 التحرير'), [new OrderItemInput('فستان', 1, 50_000)], now()->subDay()))->id);
}

it('finds duplicates by national number, email and name', function (): void {
    inWs($this->ws, function (): void {
        DB::table('contacts_contacts')->insert([
            ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'phone' => '01012345678', 'name' => null, 'email' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'phone' => '201099990000', 'name' => 'Mona Ali', 'email' => 'M@x.test', 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'phone' => '201099990001', 'name' => 'mona  ali', 'email' => 'm@x.test', 'created_at' => now(), 'updated_at' => now()],
        ]);
    });
    expect(inWs($this->ws, fn () => app(Duplicates::class)->scan()))->toBe(2);

    $pairs = inboxAs($this->h)->getJson('/v1/crm/duplicates')->assertOk()->json('data');
    expect($pairs[0]['reasons'])->toEqualCanonicalizing(['email', 'name'])->and($pairs[0]['score'])->toBe(80)
        ->and($pairs[1]['reasons'])->toBe(['phone'])->and($pairs[1]['score'])->toBe(60);

    $candidates = inboxAs($this->h)->getJson("/v1/contacts/{$this->target}/duplicates")->assertOk()->json('data');
    expect($candidates)->toHaveCount(1)->and($candidates[0]['reasons'])->toBe(['phone']);

    inboxAs($this->h)->postJson("/v1/crm/duplicates/{$pairs[1]['id']}/dismiss")->assertNoContent();
    // each tab's total and the last scan (W63), whatever the tab
    $meta = inboxAs($this->h)->getJson('/v1/crm/duplicates?status=merged')->assertOk()->assertJsonCount(0, 'data')->json('meta');
    expect($meta['totals'])->toBe(['open' => 1, 'merged' => 0, 'dismissed' => 1])->and($meta['last_scan']['customers'])->toBe(5)
        ->and($meta['last_scan']['at'])->not->toBeEmpty();
    $other = ownerWithWorkspace('Never scanned');
    expect(inboxAs($other['headers'])->getJson('/v1/crm/duplicates')->assertOk()->json('meta'))->toMatchArray(['totals' => ['open' => 0, 'merged' => 0, 'dismissed' => 0], 'last_scan' => null]);
    expect(inWs($this->ws, fn () => app(Duplicates::class)->scan()))->toBe(1); // a dismissed pair stays dismissed
    inboxAs($this->h)->getJson('/v1/crm/duplicates?status=dismissed')->assertOk()->assertJsonCount(1, 'data');

    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->postJson("/v1/crm/duplicates/{$pairs[0]['id']}/dismiss")->assertNotFound();
    inboxAs($other['headers'])->getJson("/v1/contacts/{$this->target}/duplicates")->assertNotFound();
});

it('looks every night in the workspaces whose customers changed since their last scan', function (): void {
    $due = fn (): array => app(Duplicates::class)->due(DB::connection()); // the shard's owner connection can't see the test's rows
    expect(inWs($this->ws, $due))->toContain($this->ws);

    inWs($this->ws, fn () => app(Duplicates::class)->scan());
    // the database's clock stands still inside the test's transaction: the scan happened after the customers came
    inWs($this->ws, fn () => DB::table('contacts_duplicate_scans')->update(['scanned_at' => now()->addMinutes(11)]));
    expect(inWs($this->ws, $due))->not->toContain($this->ws); // nothing new

    $this->travel(1)->hours();
    inWs($this->ws, fn () => DB::table('contacts_contacts')->where('id', $this->source)->update(['updated_at' => now()]));
    expect(inWs($this->ws, $due))->toContain($this->ws);

    $this->artisan('contacts:scan-duplicates')->assertSuccessful();
    $nightly = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'contacts:scan-duplicates'));
    expect($nightly?->expression)->toBe('10 2 * * *');
});

it('merges two customers and their conversations, keeps the history and undoes it', function (): void {
    $order = mergeOrder($this->ws, '201155556666');
    $return = (string) Str::uuid7();
    inWs($this->ws, fn () => DB::table('couriers_returns')->insert(['id' => $return, 'workspace_id' => $this->ws, 'order_id' => $order, 'contact_id' => $this->source,
        'kind' => 'return', 'status' => 'requested', 'reason_code' => 'size', 'created_at' => now(), 'updated_at' => now()]));
    inWs($this->ws, fn () => DB::table('contacts_contacts')->where('id', $this->source)->update(['email' => 'mona@x.test']));
    inWs($this->ws, fn () => app(ContactConsents::class)->revoke($this->source, ConsentPurpose::Marketing, ConsentSource::StopWord, null));
    $task = inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/v1/crm/tasks', ['title' => 'Call', 'due_at' => now()->addDay()->toIso8601String(), 'conversation_id' => $this->sourceConversation])->assertCreated()->json('data.id');

    $merge = inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $this->source])->assertCreated()->json('data');

    // one customer, one conversation with both numbers' messages; the order, the task and the opt-out follow
    inboxAs($this->h)->getJson("/v1/contacts/{$this->source}")->assertNotFound();
    $profile = inboxAs($this->h)->getJson("/v1/contacts/{$this->target}")->assertOk()->json('data');
    expect($profile['email'])->toBe('mona@x.test');
    inboxAs($this->h)->getJson('/v1/inbox/conversations')->assertOk()->assertJsonCount(1, 'data');
    $texts = array_column(inboxAs($this->h)->getJson("/v1/inbox/conversations/{$this->inbox['conversation']}/messages")->assertOk()->json('data'), 'content');
    expect(array_column($texts, 'text'))->toContain('second phone', 'السلام عليكم');
    expect(inWs($this->ws, fn () => DB::table('orders_orders')->where('id', $order)->value('contact_id')))->toBe($this->target)
        ->and(inWs($this->ws, fn () => DB::table('couriers_returns')->where('id', $return)->value('contact_id')))->toBe($this->target)
        ->and(inWs($this->ws, fn () => DB::table('contacts_tasks')->where('id', $task)->first()))->contact_id->toBe($this->target)
        ->conversation_id->toBe($this->inbox['conversation'])
        ->and(inWs($this->ws, fn () => app(ContactConsents::class)->current($this->target)['marketing']->status->value))->toBe('revoked');

    // the second number now resolves to the merged customer: a new message lands in the same conversation
    deliver($this->inbox['number'], customerWrites(from: '201155556666', text: 'again', id: 'wamid.'.Str::random(10), pnid: $this->inbox['number']->external_id));
    inboxAs($this->h)->getJson('/v1/inbox/conversations')->assertOk()->assertJsonCount(1, 'data');
    expect(collect($this->rt->sent)->pluck('data.type')->all())->toContain('conversation.merged');

    inboxAs($this->h)->getJson('/v1/crm/merges')->assertOk()->assertJsonPath('data.0.can_undo', true);
    inboxAs($this->h)->postJson("/v1/crm/merges/{$merge['id']}/undo")->assertNoContent();
    inboxAs($this->h)->postJson("/v1/crm/merges/{$merge['id']}/undo")->assertConflict();

    inboxAs($this->h)->getJson("/v1/contacts/{$this->source}")->assertOk();
    inboxAs($this->h)->getJson('/v1/inbox/conversations')->assertOk()->assertJsonCount(2, 'data');
    expect(inWs($this->ws, fn () => DB::table('orders_orders')->where('id', $order)->value('contact_id')))->toBe($this->source)
        ->and(inWs($this->ws, fn () => DB::table('couriers_returns')->where('id', $return)->value('contact_id')))->toBe($this->source)
        ->and(inWs($this->ws, fn () => DB::table('contacts_tasks')->where('id', $task)->value('conversation_id')))->toBe($this->sourceConversation)
        ->and(inWs($this->ws, fn () => DB::table('contacts_contacts')->where('id', $this->target)->value('email')))->toBeNull();
});

it('keeps a stop word from either number of a merged customer after the merge is undone', function (bool $optedOutBefore): void {
    $consents = fn (Closure $do): mixed => inWs($this->ws, fn () => $do(app(ContactConsents::class)));
    $state = fn (string $contact): array => array_map(fn ($s): string => $s->status->value, $consents(fn ($c) => $c->current($contact)));
    $consents(fn ($c) => $c->grant($this->source, ConsentPurpose::Marketing, ConsentSource::Manual, null, true));
    if ($optedOutBefore) { // then the stop word finds nothing to write
        $consents(fn ($c) => array_map(fn ($purpose) => $c->revoke($this->target, $purpose, ConsentSource::Manual, null), ConsentPurpose::cases()));
    }
    $merge = inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $this->source])->assertCreated()->json('data.id');
    deliver($this->inbox['number'], customerWrites(from: '201155556666', text: 'stop', id: 'wamid.'.Str::random(10), pnid: $this->inbox['number']->external_id));

    inboxAs($this->h)->postJson("/v1/crm/merges/{$merge}/undo")->assertNoContent();
    foreach ([$this->source, $this->target] as $contact) {
        expect($state($contact))->toBe(['marketing' => 'revoked', 'utility' => 'revoked']);
    }
})->with(['a customer who had refused nothing' => [false], 'a customer who had opted out before' => [true]]);

it('refuses to undo, with a clear problem, when a message just before the merge started a conversation for the merged-away customer (follow-up 2026-12-22)', function (): void {
    $merge = inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $this->source])->assertCreated()->json('data');

    // the race: the message resolved the source customer before the merge committed, and its conversation was created
    // after it (reproduced by letting the source resolve to itself for that one delivery)
    inWs($this->ws, fn () => DB::table('contacts_contacts')->where('id', $this->source)->update(['merged_into_id' => null]));
    deliver($this->inbox['number'], customerWrites(from: '201155556666', text: 'late', id: 'wamid.'.Str::random(10), pnid: $this->inbox['number']->external_id));
    inWs($this->ws, fn () => DB::table('contacts_contacts')->where('id', $this->source)->update(['merged_into_id' => $this->target]));
    $late = inWs($this->ws, fn () => DB::table('inbox_conversations')->where('contact_id', $this->source)->value('id'));
    expect($late)->not->toBeNull();

    inboxAs($this->h)->postJson("/v1/crm/merges/{$merge['id']}/undo")->assertConflict()->assertJsonPath('code', 'merge-undo-new-conversation');
    // nothing changed: the merge stands, the late conversation is still there, the undo can be told apart from a 500
    expect(inWs($this->ws, fn () => DB::table('contacts_contacts')->where('id', $this->source)->value('merged_into_id')))->toBe($this->target)
        ->and(inWs($this->ws, fn () => DB::table('contacts_merges')->where('id', $merge['id'])->value('undone_at')))->toBeNull()
        ->and(inWs($this->ws, fn () => DB::table('inbox_conversations')->where('id', $late)->exists()))->toBeTrue();
});

it('refuses undo after the window and merges that would loop', function (): void {
    $merge = inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $this->source])->assertCreated()->json('data');
    inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $this->target])->assertUnprocessable()->assertJsonPath('code', 'merge-same-contact');
    inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $this->source])->assertUnprocessable();

    $this->travel(25)->hours();
    inboxAs($this->h)->postJson("/v1/crm/merges/{$merge['id']}/undo")->assertConflict()->assertJsonPath('code', 'merge-undo-expired');
});

it('gates merging and keeps it inside the workspace', function (): void {
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $this->source])->assertForbidden();
    inboxAs($agent['headers'])->getJson('/v1/crm/duplicates')->assertForbidden();

    $other = inboxWithConversation('Other', '201077778888');
    $foreign = (string) inWs($other['workspace'], fn () => DB::table('contacts_contacts')->value('id'));
    inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $foreign])->assertUnprocessable();
    inboxAs($other['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $this->source])->assertNotFound();
    $merge = inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $this->source])->assertCreated()->json('data.id');
    inboxAs($other['headers'])->postJson("/v1/crm/merges/{$merge}/undo")->assertNotFound();
});

it('merges two conversations from the inbox', function (): void {
    $r = inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/inbox/conversations/{$this->inbox['conversation']}/merge", ['conversation_id' => $this->sourceConversation])->assertCreated()->json('data');
    expect($r['target_id'])->toBe($this->target)->and($r['source_id'])->toBe($this->source);
    inboxAs($this->h)->getJson('/v1/inbox/conversations')->assertOk()->assertJsonCount(1, 'data');
    inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/inbox/conversations/{$this->inbox['conversation']}/merge", ['conversation_id' => $this->inbox['conversation']])->assertUnprocessable();
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/inbox/conversations/{$this->inbox['conversation']}/merge", ['conversation_id' => $this->sourceConversation])->assertForbidden();
});

it('reads a merged customer\'s timeline events with the workspace in every part of the query, not by row-level security alone (follow-up 2026-12-22)', function (): void {
    inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$this->target}/merge", ['source_id' => $this->source])->assertCreated();
    $db = shardOf($this->ws);
    $db->flushQueryLog();
    $db->enableQueryLog();
    $types = array_column(inboxAs($this->h)->getJson("/v1/contacts/{$this->target}/timeline")->assertOk()->json('data'), 'type');
    $sql = collect($db->getQueryLog())->pluck('query')->first(fn (string $q): bool => str_contains($q, 'from contacts_events'));
    $db->disableQueryLog();

    expect($types)->toContain('contact_merged')
        ->and($sql)->toContain('from contacts_contacts c where c.workspace_id = ?::uuid and (c.id = ?::uuid or c.merged_into_id = ?::uuid)');
});
