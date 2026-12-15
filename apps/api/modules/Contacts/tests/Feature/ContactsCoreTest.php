<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Confirmation\Application\ConfirmationEngine;
use Modules\Contacts\Application\ContactActivity;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderActivity;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Domain\WorkspaceRole;

/** Contacts core (#73, #74, #79, #72, #77, #61): profile, edits, value, flags, block list, timeline, side panel. */
function coreOrder(string $ws, string $phone, int $price, ?string $status = null, bool $delivered = false): string
{
    return inWs($ws, function () use ($phone, $price, $status, $delivered): string {
        $order = app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, (string) Str::uuid(), '#'.random_int(1000, 9999), $phone, 'Mona',
            new Address(raw: '12 التحرير'), [new OrderItemInput('فستان', 1, $price)], now()->subDay()));
        if ($status !== null) {
            DB::table('orders_orders')->where('id', $order->id)->update(['status' => $status, 'delivered_at' => $delivered ? now() : null]);
        }

        return $order->id;
    });
}

function contactId(string $ws, string $phone = '201012345678'): string
{
    return (string) inWs($ws, fn () => DB::table('contacts_contacts')->where('phone', $phone)->value('id'));
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->inbox = inboxWithConversation();
    $this->ws = $this->inbox['workspace'];
    $this->h = $this->inbox['headers'];
    $this->contact = contactId($this->ws);
});

it('shows the unified profile with value, flags, conversations and consent', function (): void {
    coreOrder($this->ws, '01012345678', 100_000, 'delivered', delivered: true);
    coreOrder($this->ws, '01012345678', 50_000, 'returned');            // refused at the door
    coreOrder($this->ws, '01012345678', 70_000, 'returned', delivered: true); // returned after delivery
    coreOrder($this->ws, '01012345678', 30_000, 'cancelled');
    coreOrder($this->ws, '01012345678', 20_000);                        // open

    $p = inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}")->assertOk()->json('data');

    expect($p['phone'])->toBe('201012345678')
        ->and($p['name'])->toBe('Mona')
        ->and($p['first_seen_at'])->toBeString()
        ->and($p['last_seen_at'])->toBeString()
        ->and($p['conversations'][0]['id'])->toBe($this->inbox['conversation'])
        ->and($p['blocked'])->toBeNull()
        ->and($p['value']['counts'])->toBe(['orders' => 5, 'open' => 1, 'delivered' => 1, 'returned' => 1, 'refused' => 1, 'cancelled' => 1])
        ->and($p['value']['values'])->toBe(['orders' => 240_000, 'delivered' => 100_000, 'returned' => 70_000, 'refused' => 50_000])
        ->and($p['value']['average_order_value'])->toBe(100_000)
        ->and($p['value']['delivery_success_rate'])->toEqual(0.333)
        ->and($p['value']['refusal_rate'])->toEqual(0.333)
        ->and($p['value']['tier'])->toBe('new')
        ->and($p['value']['currency'])->toBe('EGP')
        ->and($p['consent']['may_receive'])->toBe(['marketing' => false, 'utility' => true])
        ->and($p['flags'])->toBe([]);
});

it('derives the refusals flag and keeps a manual flag with its reason, in the profile and the inbox', function (): void {
    coreOrder($this->ws, '01012345678', 50_000, 'returned');
    coreOrder($this->ws, '01012345678', 50_000, 'returned');

    $flags = inboxAs($this->h)->putJson("/v1/contacts/{$this->contact}/flag", ['reason' => 'يرفض الاستلام'])->assertOk()->json('data.flags');
    expect(array_column($flags, 'code'))->toBe(['manual', 'refusals'])
        ->and($flags[0]['reason'])->toBe('يرفض الاستلام')
        ->and($flags[0]['by'])->toBe($this->inbox['user']->id)
        ->and($flags[1]['data'])->toEqual(['refused' => 2, 'finished' => 2, 'rate' => 1]);

    $conversation = inboxAs($this->h)->getJson("/v1/inbox/conversations/{$this->inbox['conversation']}")->assertOk()->json('data.contact');
    expect($conversation['blocked'])->toBeFalse()->and(array_column($conversation['flags'], 'code'))->toBe(['manual', 'refusals']);

    inboxAs($this->h)->deleteJson("/v1/contacts/{$this->contact}/flag")->assertOk()->assertJsonPath('data.flags.0.code', 'refusals');
    inboxAs($this->h)->putJson("/v1/contacts/{$this->contact}/flag", ['reason' => ''])->assertUnprocessable();
});

it('flags an open order at or above the risk threshold only where risk is on', function (): void {
    $order = coreOrder($this->ws, '01012345678', 50_000);
    inWs($this->ws, fn () => DB::table('orders_orders')->where('id', $order)->update(['risk_score' => 85]));

    expect(inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}")->json('data.flags'))->toBe([]);
    config(['trik.features.risk' => 'all']);
    expect(inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}")->json('data.flags.0'))
        ->toMatchArray(['code' => 'high_risk_order', 'source' => 'risk', 'data' => ['order_id' => $order, 'score' => 85, 'threshold' => 70]]);
});

it('ranks customers by their delivered orders', function (int $delivered, int $price, string $tier): void {
    for ($i = 0; $i < $delivered; $i++) {
        coreOrder($this->ws, '01012345678', $price, 'delivered', delivered: true);
    }
    expect(inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}")->json('data.value.tier'))->toBe($tier);
})->with([
    'no orders' => [0, 0, 'new'],
    'one' => [1, 10_000, 'new'],
    'two' => [2, 10_000, 'regular'],
    'five' => [5, 10_000, 'vip'],
    'one big' => [1, 600_000, 'vip'],
]);

it('edits the profile with custom attributes, on the timeline and in the audit log', function (): void {
    inboxAs($this->h)->putJson('/v1/contacts/attributes', ['attributes' => [
        ['key' => 'city', 'label' => 'المدينة', 'type' => 'text'],
        ['key' => 'size', 'label' => 'Size', 'type' => 'select', 'options' => ['S', 'M', 'L']],
        ['key' => 'birthday', 'label' => 'Birthday', 'type' => 'date'],
        ['key' => 'points', 'label' => 'Points', 'type' => 'number'],
    ]])->assertOk()->assertJsonCount(4, 'data');

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $p = inboxAs($agent['headers'])->patchJson("/v1/contacts/{$this->contact}", [
        'name' => '  منى أحمد ', 'email' => 'Mona@Example.com', 'language' => 'ar',
        'attributes' => ['city' => 'Cairo', 'size' => 'm', 'birthday' => '1990-02-28', 'points' => '١٢'],
    ])->assertOk()->json('data');

    expect($p['name'])->toBe('منى أحمد')->and($p['email'])->toBe('mona@example.com')->and($p['language'])->toBe('ar')
        ->and($p['attributes'])->toEqual(['city' => 'Cairo', 'size' => 'M', 'birthday' => '1990-02-28', 'points' => 12]);

    // a null removes one key; the others stay
    expect(inboxAs($agent['headers'])->patchJson("/v1/contacts/{$this->contact}", ['attributes' => ['city' => null]])->json('data.attributes'))
        ->toEqual(['size' => 'M', 'birthday' => '1990-02-28', 'points' => 12]);

    inboxAs($agent['headers'])->patchJson("/v1/contacts/{$this->contact}", ['attributes' => ['size' => 'XXL', 'birthday' => '1990-02-30', 'nope' => 'x']])
        ->assertUnprocessable()->assertJsonValidationErrors(['attributes.size', 'attributes.birthday', 'attributes.nope']);
    inboxAs($agent['headers'])->patchJson("/v1/contacts/{$this->contact}", ['email' => 'not-an-email', 'language' => 'fr'])
        ->assertUnprocessable()->assertJsonValidationErrors(['email', 'language']);

    $audit = inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'contacts.contact_updated')->orderBy('created_at')->get());
    // both edits may share a timestamp: compare as a set, not by position
    $fields = $audit->map(fn (object $a): array => json_decode((string) $a->data, true)['fields'])->map(function (array $f): array {
        sort($f);

        return $f;
    })->sortBy(fn (array $f): int => count($f))->values()->all();
    expect($audit)->toHaveCount(2)
        ->and($fields)->toBe([['attributes'], ['attributes', 'email', 'language', 'name']])
        ->and($audit->pluck('data')->implode(' '))->not->toContain('Mona@'); // field names, never values

    $types = array_column(inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}/timeline")->json('data'), 'type');
    expect($types)->toContain('contact_updated', 'conversation_opened');

    // removing a key from the schema hides its values; adding it back shows them again
    inboxAs($this->h)->putJson('/v1/contacts/attributes', ['attributes' => [['key' => 'size', 'label' => 'Size', 'type' => 'select', 'options' => ['S', 'M']]]])->assertOk();
    expect(inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}")->json('data.attributes'))->toEqual(['size' => 'M']);
});

it('validates the attribute schema and keeps it to owners and admins', function (): void {
    inboxAs($this->h)->putJson('/v1/contacts/attributes', ['attributes' => [['key' => 'Bad Key', 'label' => 'x', 'type' => 'text']]])->assertUnprocessable();
    inboxAs($this->h)->putJson('/v1/contacts/attributes', ['attributes' => [['key' => 'a', 'label' => 'x', 'type' => 'select']]])
        ->assertUnprocessable()->assertJsonValidationErrors('attributes.0.options');
    inboxAs($this->h)->putJson('/v1/contacts/attributes', ['attributes' => [['key' => 'a', 'label' => 'x', 'type' => 'text'], ['key' => 'a', 'label' => 'y', 'type' => 'text']]])->assertUnprocessable();

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->putJson('/v1/contacts/attributes', ['attributes' => []])->assertForbidden();
    inboxAs($agent['headers'])->getJson('/v1/contacts/attributes')->assertOk();
});

it('keeps edits, blocks and flags to the roles that may', function (WorkspaceRole $role, bool $update, bool $block): void {
    $member = teammate($this->ws, $role);
    inboxAs($member['headers'])->getJson("/v1/contacts/{$this->contact}")->assertOk();
    inboxAs($member['headers'])->patchJson("/v1/contacts/{$this->contact}", ['name' => 'X'])->assertStatus($update ? 200 : 403);
    inboxAs($member['headers'])->putJson("/v1/contacts/{$this->contact}/flag", ['reason' => 'x'])->assertStatus($update ? 200 : 403);
    inboxAs($member['headers'])->putJson("/v1/contacts/{$this->contact}/block", [])->assertStatus($block ? 200 : 403);
})->with([
    'supervisor' => [WorkspaceRole::Supervisor, true, true],
    'agent' => [WorkspaceRole::Agent, true, true],
    'confirmation agent' => [WorkspaceRole::ConfirmationAgent, false, false],
    'marketer' => [WorkspaceRole::Marketer, false, false],
    'read only' => [WorkspaceRole::ReadOnly, false, false],
]);

it("never shows or changes another workspace's contact", function (): void {
    $other = ownerWithWorkspace('Other');
    foreach ([
        ['getJson', "/v1/contacts/{$this->contact}", []],
        ['patchJson', "/v1/contacts/{$this->contact}", ['name' => 'Hacked']],
        ['putJson', "/v1/contacts/{$this->contact}/block", []],
        ['deleteJson', "/v1/contacts/{$this->contact}/block", []],
        ['putJson', "/v1/contacts/{$this->contact}/flag", ['reason' => 'x']],
        ['getJson', "/v1/contacts/{$this->contact}/timeline", []],
        ['getJson', "/v1/inbox/conversations/{$this->inbox['conversation']}/customer", []],
    ] as [$method, $url, $body]) {
        inboxAs($other['headers'])->{$method}($url, $body)->assertNotFound();
    }
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->getJson("/v1/contacts/{$this->contact}")->assertForbidden();
    expect(inWs($this->ws, fn () => DB::table('contacts_contacts')->where('id', $this->contact)->value('name')))->toBe('Mona');
});

it('blocks a contact: messages still arrive, nothing automatic goes out, the inbox hides them', function (): void {
    $p = inboxAs($this->h)->putJson("/v1/contacts/{$this->contact}/block", ['reason' => 'spam'])->assertOk()->json('data.blocked');
    expect($p['reason'])->toBe('spam')->and($p['by'])->toBe($this->inbox['user']->id);

    // inbound still logged
    deliver($this->inbox['number'], customerWrites(id: 'wamid.after-block', pnid: $this->inbox['number']->external_id));
    expect(inWs($this->ws, fn () => DB::table('whatsapp_messages')->where('direction', 'in')->count()))->toBe(2);

    // the default list leaves them out; blocked=1 and contact_id find them
    expect(inboxAs($this->h)->getJson('/v1/inbox/conversations')->json('data'))->toBe([])
        ->and(inboxAs($this->h)->getJson('/v1/inbox/conversations?blocked=1')->json('data.0.contact.blocked'))->toBeTrue()
        ->and(inboxAs($this->h)->getJson("/v1/inbox/conversations?contact_id={$this->contact}")->json('data.0.id'))->toBe($this->inbox['conversation'])
        ->and(inboxAs($this->h)->getJson('/v1/contacts?blocked=1')->json('data.0'))->toMatchArray(['id' => $this->contact, 'blocked' => true, 'conversation_id' => $this->inbox['conversation']]);

    // an automatic message is logged as failed and never queued; a person's reply still goes out
    $auto = inWs($this->ws, fn () => app(SendMessage::class)->handle($this->inbox['number'], PhoneNumber::fromString('201012345678'), new TextMessage('Your order is on its way')));
    expect($auto->status->value)->toBe('failed')->and($auto->error['code'] ?? null)->toBe('contact-blocked');
    Queue::assertNothingPushed();
    inboxAs([...$this->h, 'Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/inbox/conversations/{$this->inbox['conversation']}/messages", ['type' => 'text', 'text' => 'hello'])->assertSuccessful();
    Queue::assertPushed(SendOutgoingMessage::class, 1);

    // campaigns leave them out
    inWs($this->ws, function (): void {
        app(ContactConsents::class)->grantPhones(['201012345678', '201099999999'], ConsentPurpose::Marketing, ConsentSource::Manual, null, true);
        $consents = app(ContactConsents::class);
        $audience = array_merge(...iterator_to_array($consents->audience(ConsentPurpose::Marketing), false));
        $utility = array_merge(...iterator_to_array($consents->audience(ConsentPurpose::Utility), false));
        expect(array_column($audience, 'phone'))->toBe(['201099999999'])
            ->and($consents->audienceCount(ConsentPurpose::Marketing))->toBe(1)
            ->and(array_column($utility, 'phone'))->toBe(['201099999999'])
            ->and($consents->audienceCount(ConsentPurpose::Utility))->toBe(1);
    });

    $events = inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->pluck('action')->all());
    expect($events)->toContain('contacts.contact_blocked');

    inboxAs($this->h)->deleteJson("/v1/contacts/{$this->contact}/block")->assertOk()->assertJsonPath('data.blocked', null);
    expect(inboxAs($this->h)->getJson('/v1/inbox/conversations')->json('data.0.id'))->toBe($this->inbox['conversation']);
    // unblocking restores automatic messages; the reason (free text) never went into the append-only log
    $auto = inWs($this->ws, fn () => app(SendMessage::class)->handle($this->inbox['number'], PhoneNumber::fromString('201012345678'), new TextMessage('Your order is on its way')));
    expect($auto->status->value)->toBe('queued')
        ->and(inWs($this->ws, fn () => DB::table('contacts_events')->where('contact_id', $this->contact)->pluck('data')->implode(' ')))->not->toContain('spam');
    Queue::assertPushed(SendOutgoingMessage::class, 2);
    expect(array_column(inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}/timeline")->json('data'), 'type'))
        ->toContain('contact_blocked', 'contact_unblocked');
});

it('does not ask a blocked customer to confirm an order', function (): void {
    inboxAs($this->h)->putJson("/v1/contacts/{$this->contact}/block", [])->assertOk();
    inboxAs($this->h)->putJson('/v1/confirmation/settings', ['enabled' => true, 'template_name' => 'order_confirmation'])->assertOk();
    $order = coreOrder($this->ws, '01012345678', 50_000); // a new COD order starts the engine (the listener)

    expect(inWs($this->ws, fn () => app(ConfirmationEngine::class)->start($order)))->toBeNull()
        ->and(inWs($this->ws, fn () => DB::table('confirmation_runs')->where('order_id', $order)->exists()))->toBeFalse()
        ->and((string) inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $order)->where('type', 'confirmation_skipped')->value('data')))->toContain('contact_blocked');
    Queue::assertNothingPushed();
});

it('merges the timeline across modules, a page at a time, newest first', function (): void {
    $order = coreOrder($this->ws, '01012345678', 50_000);
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order, OrderStatus::Confirmed, null, 'whatsapp'));
    inWs($this->ws, fn () => app(ContactConsents::class)->grant($this->contact, ConsentPurpose::Marketing, ConsentSource::Manual, null, true));
    inboxAs($this->h)->putJson("/v1/contacts/{$this->contact}/flag", ['reason' => 'x'])->assertOk();
    inboxAs([...$this->h, 'Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/inbox/conversations/{$this->inbox['conversation']}/notes", ['body' => 'call her after 5'])->assertCreated();

    $all = inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}/timeline?per_page=100")->assertOk()->json('data');
    expect(array_column($all, 'type'))->toEqualCanonicalizing(['conversation_opened', 'order_created', 'order_confirmed', 'consent_granted', 'contact_flagged', 'note']);
    $times = array_column($all, 'at');
    $sorted = $times;
    rsort($sorted);
    expect($times)->toBe($sorted);

    // pages of 2 give the same events, once each
    $seen = [];
    $cursor = null;
    do {
        $page = inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}/timeline?per_page=2".($cursor ? "&cursor={$cursor}" : ''))->assertOk();
        array_push($seen, ...array_column($page->json('data'), 'id'));
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);
    expect($seen)->toBe(array_column($all, 'id'));

    inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}/timeline?cursor=forged")->assertStatus(400);

    // notes only for those who see the inbox
    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    expect(array_column(inboxAs($marketer['headers'])->getJson("/v1/contacts/{$this->contact}/timeline?per_page=100")->json('data'), 'type'))->not->toContain('note');
});

it('names the workspace in the timeline queries, not only through row-level security (#547)', function (): void {
    $order = coreOrder($this->ws, '01012345678', 50_000);
    inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order, OrderStatus::Confirmed, null, 'whatsapp'));
    inboxAs($this->h)->putJson("/v1/contacts/{$this->contact}/flag", ['reason' => 'x'])->assertOk();
    inboxAs([...$this->h, 'Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/inbox/conversations/{$this->inbox['conversation']}/notes", ['body' => 'call her'])->assertCreated();
    $other = ownerWithWorkspace('Other store')['workspace'];
    $read = fn (): array => [
        app(OrderActivity::class)->forContact($this->contact, null, 50),
        app(ContactActivity::class)->forContact($this->contact, null, 50),
        app(ConversationReader::class)->notesForContact($this->contact, null, 50),
    ];
    expect(array_map('count', inWs($this->ws, $read)))->each->toBeGreaterThan(0);

    // as the table owner, row-level security doesn't apply: only the queries' own workspace filter keeps it out
    $leaked = inWs($other, function () use ($read): array {
        DB::statement('set local role '.DB::selectOne('select session_user as u')->u);
        try {
            return $read();
        } finally {
            DB::statement('set local role '.(string) config('database.connections.pgsql.role', 'trik_app'));
        }
    });
    expect($leaked)->toBe([[], [], []]);
});

it('reads a page of the timeline in a fixed number of queries', function (): void {
    for ($i = 0; $i < 10; $i++) {
        coreOrder($this->ws, '01012345678', 10_000);
    }
    // the tenant tables only, on any connection (with two shards they are not on the default one); the sign-in's catalog
    // reads and writes (token last use, feature overrides) are not the timeline's
    $n = 0;
    $on = false;
    DB::listen(function ($query) use (&$n, &$on): void {
        if ($on && preg_match('/"?(contacts|inbox|orders|whatsapp|consent)_/', $query->sql) === 1) {
            $n++;
        }
    });
    $count = function () use (&$n, &$on): int {
        [$n, $on] = [0, true];
        inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}/timeline?per_page=50")->assertOk();
        $on = false;

        return $n;
    };
    $count(); // warm: the first request reads what later ones find cached
    $few = $count();
    for ($i = 0; $i < 10; $i++) {
        coreOrder($this->ws, '01012345678', 10_000);
    }
    expect($few)->toBeGreaterThan(3)->and($count())->toBe($few);
});

it('gives the inbox customer panel everything in one call', function (): void {
    coreOrder($this->ws, '01012345678', 50_000, 'delivered', delivered: true);
    $panel = inboxAs($this->h)->getJson("/v1/inbox/conversations/{$this->inbox['conversation']}/customer")->assertOk()->json('data');
    expect($panel['contact']['id'])->toBe($this->contact)
        ->and($panel['contact']['value']['counts']['delivered'])->toBe(1)
        ->and($panel['latest_orders'])->toHaveCount(1)
        ->and($panel['contact']['consent'])->toBeArray();

    // a confirmation agent sees no consent; a custom role without contacts.contacts.view gets 403
    $ca = teammate($this->ws, WorkspaceRole::ConfirmationAgent);
    expect(inboxAs($ca['headers'])->getJson("/v1/inbox/conversations/{$this->inbox['conversation']}/customer")->assertOk()->json('data.contact.consent'))->toBeNull();
});

it('lists contacts with their conversation and finds the conversation by contact', function (): void {
    expect(inboxAs($this->h)->getJson('/v1/contacts')->json('data.0'))->toMatchArray(['id' => $this->contact, 'blocked' => false, 'conversation_id' => $this->inbox['conversation']])
        ->and(inboxAs($this->h)->getJson('/v1/inbox/conversations?contact_id='.Str::uuid())->json('data'))->toBe([]);
    inboxAs($this->h)->getJson('/v1/inbox/conversations?contact_id=nope')->assertUnprocessable();
});

describe('on a second shard', function (): void {
    beforeEach(function (): void {
        useSecondShard();
        config(['shards.placement' => 2]);
        $this->inbox2 = inboxWithConversation('Shard Two', '201055555555');
        $this->ws2 = $this->inbox2['workspace'];
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it("reads and changes the contact on the workspace's own shard", function (): void {
        expect(shardOf($this->ws2)->getName())->toBe('shard_2');
        $id = contactId($this->ws2, '201055555555');
        coreOrder($this->ws2, '01055555555', 40_000, 'delivered', delivered: true);
        $h = $this->inbox2['headers'];

        expect(inboxAs($h)->getJson("/v1/contacts/{$id}")->assertOk()->json('data.value.counts.delivered'))->toBe(1);
        inboxAs($h)->putJson("/v1/contacts/{$id}/block", ['reason' => 'spam'])->assertOk();
        expect(inboxAs($h)->getJson('/v1/inbox/conversations')->json('data'))->toBe([])
            ->and(inboxAs($h)->getJson("/v1/inbox/conversations/{$this->inbox2['conversation']}/customer")->assertOk()->json('data.contact.blocked.reason'))->toBe('spam')
            ->and(array_column(inboxAs($h)->getJson("/v1/contacts/{$id}/timeline")->json('data'), 'type'))->toContain('contact_blocked', 'order_created')
            ->and(inboxAs($this->h)->getJson("/v1/contacts/{$id}")->status())->toBe(404);
    });
});
