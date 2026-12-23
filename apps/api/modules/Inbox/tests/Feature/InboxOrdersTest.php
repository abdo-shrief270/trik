<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/*
 * Orders in the inbox (W1): the open order on each row, the order filters, the oldest wait first, the side panel's
 * counts, and the order events and payments between the messages.
 */
beforeEach(function (): void {
    config(['trik.features.risk' => 'all', 'trik.features.deposits' => 'all', 'trik.features.payment_links' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->box = inboxWithConversation('Order Inbox');
    $this->ws = $this->box['workspace'];
    $this->h = $this->box['headers'];
    $this->c = $this->box['conversation'];
    $this->contact = (string) inWs($this->ws, fn () => Conversation::query()->find($this->c)?->contact_id);
});

/** An order of a new customer who has a conversation; returns the conversation's id. */
function orderedChat(string $ws, array $order, array $conversation = []): string
{
    return inWs($ws, function () use ($order, $conversation): string {
        $o = Order::factory()->create($order);

        return Conversation::factory()->create(['contact_id' => $o->contact_id, ...$conversation])->id;
    });
}

/** A member who sees conversations and nothing of orders. */
function chatOnly(string $ws): array
{
    $role = inWs($ws, fn () => CustomRole::query()->create(['name' => 'Chat only', 'permissions' => ['inbox.conversations.view']]));
    $who = teammate($ws, WorkspaceRole::Agent);
    inWs($ws, fn () => WorkspaceMember::query()->where('user_id', $who['user']->id)->update(['role' => 'custom', 'custom_role_id' => $role->id]));
    app(PermissionGate::class)->forget();

    return $who;
}

it('shows the customer\'s most relevant open order on the row', function (): void {
    $mine = ['contact_id' => $this->contact, 'customer_phone' => '201012345678'];
    $row = fn (): mixed => inboxAs($this->h)->getJson('/v1/inbox/conversations')->assertOk()->json('data.0.order');
    expect($row())->toBeNull();

    inWs($this->ws, fn () => Order::factory()->delivered()->create([...$mine, 'number' => 'DONE', 'placed_at' => now()]));
    expect($row())->toBeNull(); // nothing open

    inWs($this->ws, fn () => Order::factory()->create([...$mine, 'number' => '1048', 'status' => OrderStatus::AwaitingDeposit, 'deposit_status' => 'requested', 'deposit_due' => 20000, 'risk_score' => 72, 'placed_at' => now()->subDays(3)]));
    inWs($this->ws, fn () => Order::factory()->create([...$mine, 'number' => '1060', 'status' => OrderStatus::Shipped, 'courier' => 'bosta', 'delivery_status' => DeliveryStatus::InTransit, 'placed_at' => now()->subDay()]));
    // the one that needs someone, though it is older
    expect($row())->toMatchArray(['number' => '1048', 'status' => 'awaiting_deposit', 'needs_deposit' => true,
        'deposit' => ['status' => 'requested', 'due' => ['amount' => 20000, 'currency' => 'EGP']], 'risk' => ['score' => 72, 'band' => 'high'], 'on_hold' => false, 'needs_call' => null]);
    expect(inboxAs($this->h)->getJson("/v1/inbox/conversations/{$this->c}")->json('data.order.number'))->toBe('1048');

    config(['trik.features.risk' => 'none']);
    expect($row()['risk'])->toBeNull();
});

it('leaves orders out for people who may not see them', function (): void {
    inWs($this->ws, fn () => Order::factory()->create(['contact_id' => $this->contact, 'customer_phone' => '201012345678']));
    $who = chatOnly($this->ws);
    expect(inboxAs($who['headers'])->getJson('/v1/inbox/conversations')->assertOk()->json('data.0'))->not->toHaveKey('order');
    inboxAs($who['headers'])->getJson('/v1/inbox/conversations?order=any')->assertForbidden()->assertJsonPath('code', 'orders-not-visible');
    expect(inboxAs($who['headers'])->getJson('/v1/inbox/counts')->assertOk()->json('data.orders'))->toBeNull();
    expect(inboxAs($who['headers'])->getJson("/v1/inbox/conversations/{$this->c}/messages")->assertOk()->json())->not->toHaveKey('order_events')->not->toHaveKey('payments');
});

it('asks the database once for a page of rows, however long', function (): void {
    $queries = function (): int {
        DB::connection(shardOf($this->ws)->getName())->flushQueryLog();
        DB::connection(shardOf($this->ws)->getName())->enableQueryLog();
        inboxAs($this->h)->getJson('/v1/inbox/conversations?per_page=50')->assertOk();
        $n = count(array_filter(DB::connection(shardOf($this->ws)->getName())->getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'select distinct on (contact_id) contact_id, id, number')));
        DB::connection(shardOf($this->ws)->getName())->disableQueryLog();

        return $n;
    };
    orderedChat($this->ws, []);
    expect($queries())->toBe(1);
    foreach (range(1, 5) as $_) {
        orderedChat($this->ws, []);
    }
    expect($queries())->toBe(1);
});

it('filters by what the order waits for, and counts the same conversations', function (): void {
    $ids = [
        'awaiting_confirmation' => orderedChat($this->ws, ['status' => OrderStatus::Confirming]),
        'awaiting_deposit' => orderedChat($this->ws, ['status' => OrderStatus::AwaitingDeposit, 'deposit_status' => 'requested', 'deposit_due' => 100]),
        'high_risk' => orderedChat($this->ws, ['status' => OrderStatus::New, 'risk_score' => 90]),
        'no_reply' => orderedChat($this->ws, ['status' => OrderStatus::Confirming, 'needs_call_at' => now(), 'needs_call_reason' => 'no_reply']),
        'delivery_issue' => orderedChat($this->ws, ['status' => OrderStatus::Shipped, 'delivery_status' => DeliveryStatus::FailedAttempt]),
    ];
    orderedChat($this->ws, ['status' => OrderStatus::New], ['status' => 'closed']); // not in the open list
    $get = fn (string $order): array => collect(inboxAs($this->h)->getJson("/v1/inbox/conversations?order={$order}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    $sorted = fn (array $list): array => collect($list)->sort()->values()->all();

    expect($get('awaiting_deposit'))->toBe([$ids['awaiting_deposit']])
        ->and($get('high_risk'))->toBe([$ids['high_risk']])
        ->and($get('no_reply'))->toBe([$ids['no_reply']])
        ->and($get('delivery_issue'))->toBe([$ids['delivery_issue']])
        ->and($get('awaiting_confirmation'))->toBe($sorted([$ids['awaiting_confirmation'], $ids['high_risk'], $ids['no_reply']]))
        ->and($get('any'))->toBe($sorted($ids))
        ->and($get('none'))->toBe([$this->c]);

    $counts = inboxAs($this->h)->getJson('/v1/inbox/counts')->assertOk()->json('data');
    expect($counts['orders'])->toBe(['any' => 5, 'awaiting_confirmation' => 3, 'awaiting_deposit' => 1, 'high_risk' => 1, 'no_reply' => 1, 'delivery_issue' => 1])
        ->and($counts['queues']['open'])->toBe(6)->and($counts['channels']['whatsapp'])->toBe(6);

    inboxAs($this->h)->getJson('/v1/inbox/conversations?order=everything')->assertUnprocessable();
    config(['trik.features.risk' => 'none']);
    inboxAs($this->h)->getJson('/v1/inbox/conversations?order=high_risk')->assertUnprocessable();

    // saved with a view, and another workspace sees none of it
    inboxAs($this->h)->postJson('/v1/inbox/views', ['name' => 'Deposits', 'filters' => ['order' => 'awaiting_deposit']])->assertCreated()->assertJsonPath('data.filters.order', 'awaiting_deposit');
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson('/v1/inbox/conversations?order=any')->assertOk()->assertJsonCount(0, 'data');
    expect(inboxAs($other['headers'])->getJson('/v1/inbox/counts')->json('data.queues.open'))->toBe(0);
});

it('finds the order of the customer a Messenger person is linked to', function (): void {
    [$linked, $stranger] = inWs($this->ws, function (): array {
        $account = (string) Str::uuid7();
        DB::table('channels_accounts')->insert(['id' => $account, 'workspace_id' => $this->ws, 'kind' => 'messenger', 'external_id' => '1001', 'name' => 'Page', 'settings' => '{}', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $order = Order::factory()->create(['number' => 'LINKED']);
        $out = [];
        foreach ([$order->contact_id, null] as $i => $contact) {
            $identity = (string) Str::uuid7();
            DB::table('channels_identities')->insert(['id' => $identity, 'workspace_id' => $this->ws, 'account_id' => $account, 'channel' => 'messenger', 'external_id' => "p{$i}", 'name' => 'P', 'contact_id' => $contact, 'created_at' => now(), 'updated_at' => now()]);
            $out[] = Conversation::factory()->create(['contact_id' => null, 'identity_id' => $identity, 'channel' => 'messenger'])->id;
        }

        return $out;
    });
    $any = inboxAs($this->h)->getJson('/v1/inbox/conversations?order=any')->assertOk()->json('data');
    expect(array_column($any, 'id'))->toBe([$linked])->and($any[0]['order']['number'])->toBe('LINKED');
    expect(collect(inboxAs($this->h)->getJson('/v1/inbox/conversations?order=none')->json('data'))->pluck('id')->all())->toContain($stranger)->toContain($this->c)->not->toContain($linked);
});

it('lists the longest wait first, page by page', function (): void {
    inWs($this->ws, fn () => Conversation::query()->whereKey($this->c)->update(['awaiting_since' => null])); // answered
    $ids = array_map(fn (int $hours): string => orderedChat($this->ws, [], ['awaiting_since' => now()->startOfSecond()->subHours($hours)]), [1, 5, 3]);
    $first = inboxAs($this->h)->getJson('/v1/inbox/conversations?sort=oldest_waiting&per_page=2')->assertOk()->json();
    $second = inboxAs($this->h)->getJson('/v1/inbox/conversations?sort=oldest_waiting&per_page=2&cursor='.$first['meta']['next_cursor'])->assertOk()->json();
    expect([...array_column($first['data'], 'id'), ...array_column($second['data'], 'id')])->toBe([$ids[1], $ids[2], $ids[0]]);
    // a cursor of one sort is refused by the other, never a 500
    inboxAs($this->h)->getJson('/v1/inbox/conversations?cursor='.$first['meta']['next_cursor'])->assertStatus(400);
    inboxAs($this->h)->getJson('/v1/inbox/conversations?sort=random')->assertUnprocessable();
});

it('counts the queues, numbers and teammates as the lists do', function (): void {
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    orderedChat($this->ws, [], ['assignee_id' => $agent['user']->id]);
    orderedChat($this->ws, [], ['snoozed_until' => now()->addDay(), 'snoozed_by' => $agent['user']->id]);
    $blocked = orderedChat($this->ws, []);
    inWs($this->ws, fn () => DB::table('contacts_contacts')->where('id', Conversation::query()->find($blocked)?->contact_id)->update(['blocked_at' => now()]));
    inboxAs([...$this->h, 'Idempotency-Key' => 'n1'])->postJson("/v1/inbox/conversations/{$this->c}/notes", ['body' => 'look', 'mentions' => [$agent['user']->id]])->assertCreated();

    $res = inboxAs($agent['headers'])->getJson('/v1/inbox/counts')->assertOk();
    expect($res->json('data.queues'))->toBe(['open' => 2, 'mine' => 1, 'unassigned' => 1, 'mentions' => 1, 'snoozed' => 1])
        ->and($res->json('data.teammates'))->toBe([['user_id' => $agent['user']->id, 'count' => 1]])
        ->and($res->json('data.numbers'))->toBe([['number_id' => $this->box['number']->id, 'count' => 1]])
        ->and($res->json('data.comments'))->toBe(0)
        ->and($res->json('meta.refresh_after'))->toBe(5);
    foreach (['' => 'open', 'assignee=me' => 'mine', 'assignee=unassigned' => 'unassigned', 'mentioned=1' => 'mentions', 'snoozed=only' => 'snoozed'] as $query => $queue) {
        expect(inboxAs($agent['headers'])->getJson('/v1/inbox/conversations?'.$query)->json('data'))->toHaveCount($res->json("data.queues.{$queue}"));
    }
    // the owner's own numbers, from the same shared entry
    expect(inboxAs($this->h)->getJson('/v1/inbox/counts')->json('data.queues'))->toMatchArray(['open' => 2, 'mine' => 0, 'mentions' => 0]);
    inboxAs(teammate($this->ws, WorkspaceRole::Marketer)['headers'])->getJson('/v1/inbox/counts')->assertForbidden();
});

it('puts the order\'s events between the messages, without what a chat shouldn\'t show', function (): void {
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('EV-1')));
    inWs($this->ws, function () use ($order): void {
        $manage = app(ManageOrder::class);
        $manage->requireDeposit($order->id, 20000, $this->box['user']->id);
        $manage->depositWaived($order->id, $this->box['user']->id, 'her brother Ali will pay');
        $manage->fixAddress(Order::query()->findOrFail($order->id), new Address('raw', Governorate::Giza, 'الدقي', 'شارع سري'), $this->box['user']->id);
        $manage->moveById($order->id, OrderStatus::Confirmed, $this->box['user']->id, 'agent');
    });
    $res = inboxAs($this->h)->getJson("/v1/inbox/conversations/{$this->c}/messages")->assertOk();
    $events = collect($res->json('order_events'));
    expect($events->pluck('type')->all())->toContain('created', 'deposit_requested', 'deposit_waived', 'address_fixed', 'status_changed')
        ->and($events->where('type', 'status_changed')->pluck('data.to')->all())->toBe(['confirmed'])
        ->and($events->firstWhere('type', 'deposit_requested'))->toMatchArray(['order_id' => $order->id, 'order_number' => '#EV-1', 'actor_id' => $this->box['user']->id, 'data' => ['amount' => 20000, 'channel' => 'agent']]);
    expect($res->getContent())->not->toContain('brother')->not->toContain('شارع سري')
        ->and(collect($res->json('order_events'))->pluck('at')->all())->toBe($events->sortByDesc('at')->pluck('at')->values()->all());
});

it('shows each event on exactly one page', function (): void {
    foreach (range(1, 3) as $i) {
        deliver($this->box['number'], customerWrites(id: "wamid.p{$i}", pnid: $this->box['number']->external_id, minutesAgo: $i * 10));
    }
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('PG-1')));
    $seen = [];
    $cursor = null;
    do {
        $page = inboxAs($this->h)->getJson("/v1/inbox/conversations/{$this->c}/messages?per_page=1".($cursor === null ? '' : '&cursor='.$cursor))->assertOk()->json();
        array_push($seen, ...array_column($page['order_events'], 'id'));
        $cursor = $page['meta']['next_cursor'];
    } while ($cursor !== null);
    $all = inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $order->id)->where('type', 'created')->pluck('id')->all());
    expect(array_unique($seen))->toHaveCount(count($seen))->and($seen)->toContain(...$all);
});

it('shows the payments the customer was asked for, in the state they are in', function (): void {
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('PAY-1')));
    $other = orderedChat($this->ws, ['number' => 'NOT-HERS']);
    $theirs = inWs($this->ws, fn () => Order::query()->where('number', 'NOT-HERS')->value('id'));
    $link = fn (string $orderId, string $purpose, string $status, array $extra = []): array => ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'order_id' => $orderId, 'provider' => 'paymob', 'purpose' => $purpose, 'amount' => 20000,
        'currency' => 'EGP', 'status' => $status, 'token_hash' => hash('sha256', Str::random()), 'url' => 'https://pay.example/secret', 'expires_at' => now()->addDay(), 'paid_at' => null, 'created_at' => now(), 'updated_at' => now(), ...$extra];
    inWs($this->ws, fn () => DB::table('payments_links')->insert([
        $link($order->id, 'order', 'open', ['expires_at' => now()->subMinute()]), $link($order->id, 'prepaid', 'paid', ['paid_at' => now()]), $link((string) $theirs, 'order', 'open'),
    ]));
    inWs($this->ws, fn () => DB::table('payments_deposits')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'order_id' => $order->id, 'customer_phone' => '201012345678', 'amount' => 5000, 'currency' => 'EGP', 'method' => 'manual', 'status' => 'requested', 'instructions' => 'InstaPay me', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]));

    $res = inboxAs($this->h)->getJson("/v1/inbox/conversations/{$this->c}/messages")->assertOk();
    $payments = collect($res->json('payments'))->keyBy('purpose');
    expect($payments)->toHaveCount(3)
        ->and($payments['order']['status'])->toBe('expired') // its time is up, though the tick hasn't closed it yet
        ->and($payments['prepaid'])->toMatchArray(['status' => 'paid', 'method' => 'link', 'provider' => 'paymob', 'amount' => ['amount' => 20000, 'currency' => 'EGP']])
        ->and($payments['deposit'])->toMatchArray(['status' => 'open', 'method' => 'transfer', 'provider' => null]);
    expect($res->getContent())->not->toContain('pay.example')->not->toContain('InstaPay me');
    config(['trik.features.payment_links' => 'none', 'trik.features.deposits' => 'none']);
    expect(inboxAs($this->h)->getJson("/v1/inbox/conversations/{$this->c}/messages")->json('payments'))->toBe([]);
});
