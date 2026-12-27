<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/*
 * The inbox filters add up: several values in one filter are alternatives, the filters together all hold, and one value
 * means what it always did.
 */
beforeEach(function (): void {
    config(['trik.features.risk' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Filters Inbox');
    $this->ws = $this->owner['workspace'];
    $this->h = $this->owner['headers'];
    $this->mona = teammate($this->ws, WorkspaceRole::Agent)['user']->id;
    $this->karim = teammate($this->ws, WorkspaceRole::Agent)['user']->id;
});

/** A conversation of the filters inbox, by its name in the test. */
function filterChat(string $ws, array $state = [], ?array $order = null): string
{
    return inWs($ws, function () use ($state, $order): string {
        $contact = $order === null ? [] : ['contact_id' => Order::factory()->create($order)->contact_id];

        return Conversation::factory()->create([...$contact, ...$state])->id;
    });
}

/** @return list<string> the names of the conversations the list answers with */
function filtered(array $headers, array $names, string $query): array
{
    app(PermissionGate::class)->forget();
    $ids = array_column(inboxAs($headers)->getJson('/v1/inbox/conversations?'.$query)->assertOk()->json('data'), 'id');

    return array_keys(array_filter($names, fn (string $id): bool => in_array($id, $ids, true)));
}

it('takes several people in one filter, mine and nobody\'s among them', function (): void {
    $c = ['mine' => filterChat($this->ws, ['assignee_id' => $this->owner['user']->id]), 'mona' => filterChat($this->ws, ['assignee_id' => $this->mona]),
        'karim' => filterChat($this->ws, ['assignee_id' => $this->karim]), 'nobody' => filterChat($this->ws)];

    expect(filtered($this->h, $c, 'assignee=me'))->toBe(['mine'])
        ->and(filtered($this->h, $c, 'assignee=unassigned'))->toBe(['nobody'])
        ->and(filtered($this->h, $c, "assignee={$this->mona}"))->toBe(['mona'])
        ->and(filtered($this->h, $c, 'assignee=me,unassigned'))->toBe(['mine', 'nobody'])
        ->and(filtered($this->h, $c, "assignee={$this->mona},{$this->karim}"))->toBe(['mona', 'karim'])
        ->and(filtered($this->h, $c, "assignee=me,{$this->mona},unassigned,me,{$this->owner['user']->id}"))->toBe(['mine', 'mona', 'nobody']) // twice is once
        ->and(filtered($this->h, $c, 'assignee='.Str::uuid()))->toBe([]);
});

it('takes several teams, tags and numbers, and never another workspace\'s', function (): void {
    [$sales, $support, $other] = array_map(fn (string $name): string => inboxAs($this->h)->postJson('/v1/team/teams', ['name' => $name])->assertCreated()->json('data.id'), ['Sales', 'Support', 'Other']);
    [$vip, $return] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $n = inWs($this->ws, fn (): array => array_map(fn (int $i): string => app(ConnectNumber::class)->handle(Provider::Fake, "PNID-F{$i}", ['api_key' => 'k'])->id, [1, 2, 3]));
    inWs($this->ws, function () use ($vip, $return): void {
        foreach ([$vip => 'VIP', $return => 'Return'] as $id => $name) {
            DB::table('inbox_tags')->insert(['id' => $id, 'workspace_id' => $this->ws, 'name' => $name, 'color' => 'gray', 'created_at' => now(), 'updated_at' => now()]);
        }
    });
    $c = ['a' => filterChat($this->ws, ['team_id' => $sales, 'number_id' => $n[0]]), 'b' => filterChat($this->ws, ['team_id' => $support, 'number_id' => $n[1]]),
        'c' => filterChat($this->ws, ['team_id' => $other, 'number_id' => $n[2]]), 'd' => filterChat($this->ws)];
    $tag = fn (string $conversation, string $tag) => DB::table('inbox_conversation_tags')->insert(['workspace_id' => $this->ws, 'conversation_id' => $conversation, 'tag_id' => $tag, 'created_at' => now()]);
    inWs($this->ws, fn () => [$tag($c['a'], $vip), $tag($c['a'], $return), $tag($c['b'], $return)]);

    expect(filtered($this->h, $c, "team={$sales}"))->toBe(['a'])
        ->and(filtered($this->h, $c, "team={$sales},{$support}"))->toBe(['a', 'b'])
        ->and(filtered($this->h, $c, 'team=none'))->toBe(['d'])
        ->and(filtered($this->h, $c, "team=none,{$support}"))->toBe(['b', 'd'])
        ->and(filtered($this->h, $c, "tag={$vip}"))->toBe(['a'])
        ->and(filtered($this->h, $c, "tag={$return}"))->toBe(['a', 'b'])
        ->and(inboxAs($this->h)->getJson("/v1/inbox/conversations?tag={$vip},{$return}")->json('data'))->toHaveCount(2) // both tags: one row
        ->and(filtered($this->h, $c, "number={$n[0]},{$n[2]}"))->toBe(['a', 'c'])
        ->and(filtered($this->h, $c, "number={$n[0]},{$n[1]}&tag={$return}&team={$support},none"))->toBe(['b']);

    // another workspace's ids find nothing there, and nothing of here
    $stranger = ownerWithWorkspace('Strangers');
    $theirs = ['x' => filterChat($stranger['workspace'], ['number_id' => null])];
    foreach (["team={$sales},{$support}", "tag={$vip},{$return}", "number={$n[0]},{$n[1]}", "assignee={$this->mona},{$this->karim}"] as $query) {
        expect(inboxAs($stranger['headers'])->getJson('/v1/inbox/conversations?'.$query)->assertOk()->json('data'))->toBe([]);
    }
    expect(filtered($stranger['headers'], [...$c, ...$theirs], "team=none,{$sales}"))->toBe(['x']);
});

it('reads a number and another channel as one filter', function (): void {
    [$one, $two] = inWs($this->ws, fn (): array => array_map(fn (int $i): string => app(ConnectNumber::class)->handle(Provider::Fake, "PNID-G{$i}", ['api_key' => 'k'])->id, [1, 2]));
    $messenger = inWs($this->ws, function (): string {
        [$account, $identity] = [(string) Str::uuid7(), (string) Str::uuid7()];
        DB::table('channels_accounts')->insert(['id' => $account, 'workspace_id' => $this->ws, 'kind' => 'messenger', 'external_id' => '1001', 'name' => 'Page', 'settings' => '{}', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('channels_identities')->insert(['id' => $identity, 'workspace_id' => $this->ws, 'account_id' => $account, 'channel' => 'messenger', 'external_id' => 'p1', 'name' => 'P', 'created_at' => now(), 'updated_at' => now()]);

        return Conversation::factory()->create(['contact_id' => null, 'identity_id' => $identity, 'channel' => 'messenger'])->id;
    });
    $c = ['one' => filterChat($this->ws, ['number_id' => $one]), 'two' => filterChat($this->ws, ['number_id' => $two]), 'gone' => filterChat($this->ws), 'messenger' => $messenger];

    expect(filtered($this->h, $c, "number={$one}"))->toBe(['one'])
        ->and(filtered($this->h, $c, "number={$one}&channel=whatsapp"))->toBe(['one'])
        ->and(filtered($this->h, $c, "number={$one}&channel=messenger"))->toBe(['one', 'messenger'])
        ->and(filtered($this->h, $c, "number={$one},{$two}&channel=whatsapp,messenger"))->toBe(['one', 'two', 'messenger'])
        ->and(filtered($this->h, $c, 'channel=whatsapp,messenger'))->toBe(array_keys($c))
        ->and(filtered($this->h, $c, "number={$one}&channel=messenger&assignee=me"))->toBe([]);
});

it('takes several order groups, no open order among them, with the other filters', function (): void {
    $c = [
        'confirm' => filterChat($this->ws, ['assignee_id' => $this->karim], ['status' => OrderStatus::Confirming]),
        'deposit' => filterChat($this->ws, [], ['status' => OrderStatus::AwaitingDeposit, 'deposit_status' => 'requested', 'deposit_due' => 100]),
        'risky' => filterChat($this->ws, [], ['status' => OrderStatus::New, 'risk_score' => 90]),
        'delivery' => filterChat($this->ws, ['assignee_id' => $this->karim], ['status' => OrderStatus::Shipped, 'delivery_status' => DeliveryStatus::FailedAttempt]),
        'done' => filterChat($this->ws, ['assignee_id' => $this->karim], ['status' => OrderStatus::Delivered]),
    ];
    expect(filtered($this->h, $c, 'order=awaiting_deposit,delivery_issue'))->toBe(['deposit', 'delivery'])
        ->and(filtered($this->h, $c, 'order=high_risk,awaiting_deposit'))->toBe(['deposit', 'risky'])
        ->and(filtered($this->h, $c, 'order=none,awaiting_deposit'))->toBe(['deposit', 'done'])
        ->and(filtered($this->h, $c, 'order=any,awaiting_deposit'))->toBe(['confirm', 'deposit', 'risky', 'delivery'])
        ->and(filtered($this->h, $c, 'order=any,none'))->toBe(array_keys($c))
        ->and(filtered($this->h, $c, "channel=whatsapp&order=awaiting_confirmation,delivery_issue&assignee={$this->karim}"))->toBe(['confirm', 'delivery'])
        ->and(filtered($this->h, $c, "order=awaiting_deposit,high_risk&assignee={$this->karim}"))->toBe([]);

    // each value is checked, wherever it stands in the list
    config(['trik.features.risk' => 'none']);
    foreach (['any,high_risk', 'high_risk,none', 'awaiting_deposit,high_risk'] as $list) {
        inboxAs($this->h)->getJson("/v1/inbox/conversations?order={$list}")->assertUnprocessable()->assertJsonValidationErrorFor('order');
    }
    $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Chat only', 'permissions' => ['inbox.conversations.view']]));
    $who = teammate($this->ws, WorkspaceRole::Agent);
    inWs($this->ws, fn () => WorkspaceMember::query()->where('user_id', $who['user']->id)->update(['role' => 'custom', 'custom_role_id' => $role->id]));
    app(PermissionGate::class)->forget();
    foreach (['none', 'none,any', 'none,awaiting_deposit'] as $list) {
        inboxAs($who['headers'])->getJson("/v1/inbox/conversations?order={$list}")->assertForbidden()->assertJsonPath('code', 'orders-not-visible');
    }
});

it('refuses lists it can\'t read, and more than 20 values', function (): void {
    $ids = fn (int $n): string => implode(',', array_map(fn (): string => (string) Str::uuid7(), range(1, $n)));
    foreach (['assignee=me,', 'assignee=,me', 'assignee=me,someone', 'team=none,,none', 'team=sales', 'tag=none', 'tag='.$ids(1).',x', 'number=1', 'order=any,everything', 'order=', 'assignee[]=me',
        'tag='.$ids(21), 'number='.$ids(21), 'assignee='.$ids(21), 'team='.$ids(21)] as $bad) {
        inboxAs($this->h)->getJson('/v1/inbox/conversations?'.$bad)->assertUnprocessable();
    }
    foreach (['tag', 'number', 'assignee', 'team'] as $filter) {
        inboxAs($this->h)->getJson("/v1/inbox/conversations?{$filter}=".$ids(20))->assertOk();
    }
});

it('saves several values with a view, and reads the views saved before', function (): void {
    $tags = Str::uuid7().','.Str::uuid7();
    $filters = ['assignee' => "me,{$this->mona}", 'team' => 'none', 'tag' => $tags, 'channel' => 'whatsapp,messenger', 'order' => 'awaiting_confirmation,no_reply'];
    inboxAs($this->h)->postJson('/v1/inbox/views', ['name' => 'Several', 'filters' => $filters])->assertCreated()->assertJsonPath('data.filters', $filters);
    foreach ([['assignee' => 'me,bob'], ['tag' => 'x'], ['order' => 'any,x'], ['number' => ['a']]] as $bad) {
        inboxAs($this->h)->postJson('/v1/inbox/views', ['name' => 'Bad', 'filters' => $bad])->assertUnprocessable()->assertJsonValidationErrorFor('filters.'.array_key_first($bad));
    }
});

/** @return array<string, mixed> the panel's numbers under a query */
function panel(array $headers, string $query = ''): array
{
    app(PermissionGate::class)->forget();
    Cache::flush();

    return inboxAs($headers)->getJson('/v1/inbox/counts?'.$query)->assertOk()->json('data');
}

it('counts each group under the others\' filters, the same as the list does', function (): void {
    [$one, $two] = inWs($this->ws, fn (): array => array_map(fn (int $i): string => app(ConnectNumber::class)->handle(Provider::Fake, "PNID-N{$i}", ['api_key' => 'k'])->id, [1, 2]));
    [$account, $linked, $tag] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    inWs($this->ws, function () use ($account, $linked, $tag): void {
        DB::table('channels_accounts')->insert(['id' => $account, 'workspace_id' => $this->ws, 'kind' => 'messenger', 'external_id' => '1001', 'name' => 'Page', 'settings' => '{}', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        // a Messenger person linked to a customer who waits for a delivery
        $order = Order::factory()->create(['status' => OrderStatus::Shipped, 'delivery_status' => DeliveryStatus::FailedAttempt]);
        DB::table('channels_identities')->insert(['id' => $linked, 'workspace_id' => $this->ws, 'account_id' => $account, 'channel' => 'messenger', 'external_id' => 'p1', 'name' => 'P', 'contact_id' => $order->contact_id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inbox_tags')->insert(['id' => $tag, 'workspace_id' => $this->ws, 'name' => 'VIP', 'color' => 'gray', 'created_at' => now(), 'updated_at' => now()]);
        Conversation::factory()->create(['contact_id' => null, 'identity_id' => $linked, 'channel' => 'messenger', 'assignee_id' => $this->karim]);
        Conversation::factory()->create(['contact_id' => $order->contact_id, 'number_id' => null]); // the same customer on WhatsApp
    });
    $me = $this->owner['user']->id;
    $orders = [null, ['status' => OrderStatus::Confirming], ['status' => OrderStatus::New, 'risk_score' => 90], ['status' => OrderStatus::AwaitingDeposit, 'deposit_status' => 'requested', 'deposit_due' => 100], ['status' => OrderStatus::Delivered]];
    foreach (range(0, 19) as $i) {
        $id = filterChat($this->ws, ['assignee_id' => [$me, $this->mona, $this->karim, null][$i % 4], 'number_id' => [$one, $two, $one][$i % 3], 'unread_count' => $i % 2, 'awaiting_since' => $i % 3 === 0 ? now()->subHour() : null,
            'status' => $i === 7 ? 'closed' : 'open', 'snoozed_until' => $i === 8 ? now()->addDay() : null], $orders[$i % 5]);
        if ($i % 2 === 0) {
            inWs($this->ws, fn () => DB::table('inbox_conversation_tags')->insert(['workspace_id' => $this->ws, 'conversation_id' => $id, 'tag_id' => $tag, 'created_at' => now()]));
        }
    }
    $count = fn (array $filters): int => count(inboxAs($this->h)->getJson('/v1/inbox/conversations?per_page=100&'.http_build_query($filters))->assertOk()->json('data'));
    $without = fn (array $filters, string ...$keys): array => array_diff_key($filters, array_flip($keys));

    foreach ([
        [], ['channel' => 'whatsapp'], ['number' => $one], ['number' => $two, 'channel' => 'messenger'], ['assignee' => 'me'], ['assignee' => "unassigned,{$this->karim}"], ['order' => 'awaiting_confirmation'],
        ['order' => 'none,awaiting_deposit'], ['order' => 'delivery_issue', 'assignee' => $this->karim], ['channel' => 'whatsapp', 'order' => 'awaiting_confirmation,high_risk', 'assignee' => "{$this->karim},{$this->mona}"],
        ['unread' => '1', 'order' => 'any'], ['tag' => $tag, 'number' => $one, 'assignee' => "me,{$this->karim}"], ['status' => 'all', 'snoozed' => 'include', 'channel' => 'messenger'], ['sort' => 'oldest_waiting', 'order' => 'any'],
    ] as $filters) {
        $panel = panel($this->h, http_build_query($filters));
        $say = json_encode($filters);
        expect($panel['total'])->toBe($count($filters), "total {$say}")->and($panel['partial'])->toBeFalse()
            ->and($panel['queues']['open'])->toBe($count([]), "the queues stay as they are {$say}");
        foreach (['whatsapp', 'messenger'] as $channel) {
            expect($panel['channels'][$channel])->toBe($count([...$without($filters, 'number', 'channel'), 'channel' => $channel]), "{$channel} {$say}");
        }
        foreach ([$one, $two] as $number) {
            expect(collect($panel['numbers'])->firstWhere('number_id', $number)['count'] ?? 0)->toBe($count([...$without($filters, 'number', 'channel'), 'number' => $number]), "number {$say}");
        }
        foreach ([$me, $this->mona, $this->karim] as $person) {
            expect(collect($panel['teammates'])->firstWhere('user_id', $person)['count'] ?? 0)->toBe($count([...$filters, 'assignee' => $person]), "teammate {$say}");
        }
        foreach ($panel['orders'] as $group => $n) {
            expect($n)->toBe($count([...$filters, 'order' => $group]), "{$group} {$say}");
        }
    }
});

it('keeps the counts to what a person may see, and each person\'s own apart', function (): void {
    filterChat($this->ws, ['assignee_id' => $this->owner['user']->id], ['status' => OrderStatus::Confirming, 'customer_name' => 'Hana']);
    filterChat($this->ws, ['assignee_id' => $this->mona]);
    $mona = teammate($this->ws, WorkspaceRole::Agent);
    // `me` is whoever asks, though both ask the same question within seconds
    expect(inboxAs($this->h)->getJson('/v1/inbox/counts?assignee=me')->assertOk()->json('data.total'))->toBe(1)
        ->and(inboxAs($mona['headers'])->getJson('/v1/inbox/counts?assignee=me')->assertOk()->json('data.total'))->toBe(0);

    $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Chat only', 'permissions' => ['inbox.conversations.view']]));
    $who = teammate($this->ws, WorkspaceRole::Agent);
    inWs($this->ws, fn () => WorkspaceMember::query()->where('user_id', $who['user']->id)->update(['role' => 'custom', 'custom_role_id' => $role->id]));
    app(PermissionGate::class)->forget();
    // the same answer is kept for both: one sees the orders' part, the other never does
    expect(inboxAs($this->h)->getJson('/v1/inbox/counts?channel=whatsapp')->assertOk()->json('data.orders.any'))->toBe(1)
        ->and(inboxAs($who['headers'])->getJson('/v1/inbox/counts?channel=whatsapp')->assertOk()->json('data.orders'))->toBeNull();
    foreach (['order=any', 'order=none', 'channel=whatsapp&order=awaiting_deposit,none'] as $query) {
        inboxAs($who['headers'])->getJson('/v1/inbox/counts?'.$query)->assertForbidden()->assertJsonPath('code', 'orders-not-visible');
    }
    config(['trik.features.risk' => 'none']);
    app(PermissionGate::class)->forget();
    inboxAs($this->h)->getJson('/v1/inbox/counts?order=any,high_risk')->assertUnprocessable();
    expect(inboxAs($this->h)->getJson('/v1/inbox/counts?channel=whatsapp')->assertOk()->json('data.orders'))->not->toHaveKey('high_risk');

    // another workspace: its own numbers, whatever ids it names
    $stranger = ownerWithWorkspace('Strangers');
    expect(panel($stranger['headers'], "assignee={$this->mona}"))->toMatchArray(['total' => 0, 'teammates' => [], 'numbers' => []]);
    inboxAs($this->h)->getJson('/v1/inbox/counts?assignee=bob')->assertUnprocessable();
    inboxAs($this->h)->getJson('/v1/inbox/counts?sort=random')->assertUnprocessable();
});

it('answers any set of filters with the same few queries', function (): void {
    foreach ([$this->mona, $this->karim, null] as $who) {
        filterChat($this->ws, ['assignee_id' => $who], ['status' => OrderStatus::Confirming]);
    }
    $queries = function (string $query): int {
        Cache::flush();
        $db = DB::connection(shardOf($this->ws)->getName());
        $db->flushQueryLog();
        $db->enableQueryLog();
        inboxAs($this->h)->getJson('/v1/inbox/counts?'.$query)->assertOk();
        $n = count(array_filter($db->getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'inbox_conversations')));
        $db->disableQueryLog();

        return $n;
    };
    // the whole panel, the snoozed and the mentions; with filters, one more
    expect($queries(''))->toBe(3)->and($queries('status=open&snoozed=exclude&sort=newest'))->toBe(3)
        ->and($queries("channel=whatsapp,messenger&order=any,none&assignee=me,{$this->mona},{$this->karim}"))->toBe(4);
});
