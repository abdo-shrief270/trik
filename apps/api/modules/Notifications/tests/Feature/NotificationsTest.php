<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Confirmation\Application\ConfirmationEngine;
use Modules\Contacts\Application\TaskReminders;
use Modules\Inbox\Application\ChannelActivity;
use Modules\Inbox\Application\RecordChannelActivity;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Notifications\Application\NotificationFeed;
use Modules\Notifications\Infrastructure\Models\Notification;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Application\TemplateManager;
use Modules\WhatsApp\Domain\Inbound\TemplateStatusUpdate;
use Modules\WhatsApp\Infrastructure\Models\ManagedTemplate;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/*
 * The per-person notifications feed (W64) and preferences (S1): mentions and assignments arrive with the change, each
 * person sees and marks only their own, inside the workspace, and only what they chose to hear about.
 */
beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->box = inboxWithConversation('Notify Store'); // the owner, and Mona's conversation
    $this->ws = $this->box['workspace'];
    $this->c = $this->box['conversation'];
    $this->agent = teammate($this->ws, WorkspaceRole::Agent);
    $this->supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
});

function nfNote(array $headers, string $conversation, array $mentions): void
{
    inboxAs([...$headers, 'Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/inbox/conversations/{$conversation}/notes", ['body' => 'please call her', 'mentions' => $mentions])->assertCreated();
}

it('tells a mentioned teammate, with the names looked up when read, and in real time', function (): void {
    nfNote($this->agent['headers'], $this->c, [$this->supervisor['user']->id]);

    $feed = inboxAs($this->supervisor['headers'])->getJson('/v1/notifications')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($feed['kind'])->toBe('mention')->and($feed['event'])->toBe('mentioned')->and($feed['target'])->toBe(['type' => 'conversation', 'id' => $this->c])
        ->and($feed['actor'])->toBe(['id' => $this->agent['user']->id, 'name' => $this->agent['user']->name])
        ->and($feed['data']['customer_name'])->toBe('Mona')->and($feed['read'])->toBeFalse();
    // nothing personal is stored on the row
    expect(inWs($this->ws, fn () => Notification::query()->sole()->data))->not->toHaveKey('customer_name');
    $sent = collect($this->realtime->sent)->firstWhere('data.type', 'notification.created');
    expect($sent['channel'])->toBe('user:'.$this->supervisor['user']->id)->and($sent['data']['sound'])->toBeTrue();
    // the author is never told about their own note
    inboxAs($this->agent['headers'])->getJson('/v1/notifications')->assertOk()->assertJsonCount(0, 'data');
});

it('tells the new assignee, not the person who assigned it to themselves', function (): void {
    inboxAs($this->box['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['assignee_id' => $this->agent['user']->id])->assertOk();
    inboxAs($this->agent['headers'])->getJson('/v1/notifications?kind=assignment')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event', 'assigned')->assertJsonPath('data.0.data.source', 'person')->assertJsonPath('data.0.actor.id', $this->box['user']->id);
    inboxAs($this->agent['headers'])->getJson('/v1/notifications?kind=mention')->assertOk()->assertJsonCount(0, 'data');

    inboxAs($this->supervisor['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['assignee_id' => $this->supervisor['user']->id])->assertOk();
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications')->assertOk()->assertJsonCount(0, 'data');
});

it('tells the order\'s owner about a failed delivery, once per attempt, and nobody when it has none', function (): void {
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('NF-1')));
    $status = fn (DeliveryStatus $s) => inWs($this->ws, fn () => app(ManageOrder::class)->recordDelivery($order->id, $s, 'courier:fake'));
    $status(DeliveryStatus::FailedAttempt);
    expect(inWs($this->ws, fn () => Notification::query()->count()))->toBe(0);

    inWs($this->ws, fn () => Order::query()->whereKey($order->id)->update(['owner_id' => $this->agent['user']->id]));
    $status(DeliveryStatus::OutForDelivery);
    $status(DeliveryStatus::FailedAttempt);
    $status(DeliveryStatus::FailedAttempt); // the courier says it again
    inboxAs($this->agent['headers'])->getJson('/v1/notifications?kind=order')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event', 'delivery_failed')->assertJsonPath('data.0.target', ['type' => 'order', 'id' => $order->id])->assertJsonPath('data.0.data.order_number', '#NF-1');
});

it('names nobody the reader may no longer see', function (): void {
    nfNote($this->agent['headers'], $this->c, [$this->supervisor['user']->id]);
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications')->assertJsonPath('data.0.data.customer_name', 'Mona');
    // moved to a role without the inbox: the item stays, the customer's name doesn't
    WorkspaceMember::query()->where('workspace_id', $this->ws)->where('user_id', $this->supervisor['user']->id)->first()?->update(['role' => WorkspaceRole::Marketer]);
    app(PermissionGate::class)->forget();
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.data.customer_name');
});

it('counts unread by kind and marks only the person\'s own read', function (): void {
    nfNote($this->agent['headers'], $this->c, [$this->supervisor['user']->id]);
    nfNote($this->box['headers'], $this->c, [$this->supervisor['user']->id, $this->agent['user']->id]);
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications/unread-count')->assertOk()
        ->assertJsonPath('data.unread', 2)->assertJsonPath('data.by_kind.mention', 2)->assertJsonPath('data.by_kind.order', 0);
    $mine = inboxAs($this->supervisor['headers'])->getJson('/v1/notifications')->json('data.*.id');
    $theirs = inboxAs($this->agent['headers'])->getJson('/v1/notifications')->json('data.0.id');

    // someone else's id is ignored
    inboxAs($this->supervisor['headers'])->postJson('/v1/notifications/read', ['ids' => [$theirs]])->assertOk()->assertJsonPath('data.marked', 0);
    inboxAs($this->agent['headers'])->getJson('/v1/notifications?unread=1')->assertJsonCount(1, 'data');

    inboxAs($this->supervisor['headers'])->postJson('/v1/notifications/read', ['ids' => [$mine[0]]])->assertOk()->assertJsonPath('data.marked', 1)->assertJsonPath('data.unread', 1);
    expect(collect($this->realtime->sent)->where('data.type', 'notification.read')->pluck('channel')->all())->toBe(['user:'.$this->supervisor['user']->id]);
    inboxAs($this->supervisor['headers'])->postJson('/v1/notifications/read', ['all' => true])->assertOk()->assertJsonPath('data.marked', 1)->assertJsonPath('data.unread', 0);
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications?unread=1')->assertJsonCount(0, 'data');
    inboxAs($this->supervisor['headers'])->postJson('/v1/notifications/read', [])->assertUnprocessable();
    inboxAs($this->supervisor['headers'])->postJson('/v1/notifications/read', ['ids' => ['x']])->assertUnprocessable();
});

it('keeps each workspace\'s notifications to itself', function (): void {
    nfNote($this->agent['headers'], $this->c, [$this->supervisor['user']->id]);
    $id = inboxAs($this->supervisor['headers'])->getJson('/v1/notifications')->json('data.0.id');

    // the same person in another workspace sees none of them and can't mark them
    $other = ownerWithWorkspace('Other Store');
    $them = ['Authorization' => $this->supervisor['headers']['Authorization'], 'X-Workspace-Id' => $other['workspace']];
    expect(inboxAs($them)->getJson('/v1/notifications')->status())->toBeIn([403, 404]); // not a member there
    inboxAs($other['headers'])->getJson('/v1/notifications')->assertOk()->assertJsonCount(0, 'data');
    inboxAs($other['headers'])->postJson('/v1/notifications/read', ['ids' => [$id]])->assertOk()->assertJsonPath('data.marked', 0);
    expect(inWs($this->ws, fn () => Notification::query()->whereNull('read_at')->count()))->toBe(1);
});

it('follows each person\'s choices: off in the app means no notification', function (): void {
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications/preferences')->assertOk()
        ->assertJsonPath('data.delivered_channels', ['in_app', 'sound'])
        ->assertJsonPath('data.events.0', ['event' => 'assigned', 'kind' => 'assignment', 'in_app' => true, 'sound' => true, 'email' => false, 'push' => false]);
    inboxAs($this->supervisor['headers'])->putJson('/v1/notifications/preferences', ['events' => ['mentioned' => ['in_app' => false], 'assigned' => ['sound' => false]]])->assertOk()
        ->assertJsonPath('data.events.1.in_app', false)->assertJsonPath('data.events.0.sound', false)->assertJsonPath('data.events.0.in_app', true);
    inboxAs($this->supervisor['headers'])->putJson('/v1/notifications/preferences', ['events' => ['nope' => ['in_app' => false]]])->assertUnprocessable();
    inboxAs($this->supervisor['headers'])->putJson('/v1/notifications/preferences', ['events' => ['mentioned' => ['fax' => true]]])->assertUnprocessable();

    nfNote($this->agent['headers'], $this->c, [$this->supervisor['user']->id]);
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications')->assertJsonCount(0, 'data');
    // the agent's choices are their own
    inboxAs($this->agent['headers'])->getJson('/v1/notifications/preferences')->assertJsonPath('data.events.1.in_app', true);
    inboxAs($this->supervisor['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['assignee_id' => $this->agent['user']->id])->assertOk();
    expect(collect($this->realtime->sent)->firstWhere('data.type', 'notification.created')['data']['sound'])->toBeTrue();
});

it('writes nothing while the feature is off, and hides the routes', function (): void {
    config(['trik.features.notifications' => 'none']);
    nfNote($this->agent['headers'], $this->c, [$this->supervisor['user']->id]);
    expect(inWs($this->ws, fn () => Notification::query()->count()))->toBe(0);
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications')->assertNotFound();
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications/preferences')->assertNotFound();
});

it('deletes notifications after the keep period', function (): void {
    nfNote($this->agent['headers'], $this->c, [$this->supervisor['user']->id]);
    $this->travel(31)->days();
    nfNote($this->agent['headers'], $this->c, [$this->supervisor['user']->id]);
    expect(inWs($this->ws, fn (): int => NotificationFeed::prune(shardOf($this->ws), 30)))->toBe(1)
        ->and(inWs($this->ws, fn () => Notification::query()->count()))->toBe(1);
});

it('tells the order\'s owner, or who has the customer\'s chat, about its deposit, its refusal and a call', function (): void {
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('NF-2'))); // Mona's, like the conversation
    $events = fn (array $who): array => collect(inboxAs($who['headers'])->getJson('/v1/notifications?kind=order')->assertOk()->json('data'))->pluck('event')->all();

    // nobody has the order or the chat: nobody is told
    inWs($this->ws, fn () => app(ManageOrder::class)->markNeedsCall($order->id, 'no_reply'));
    expect(inWs($this->ws, fn () => Notification::query()->where('event', 'order_needs_call')->count()))->toBe(0);

    inboxAs($this->box['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['assignee_id' => $this->agent['user']->id])->assertOk();
    inWs($this->ws, function () use ($order): void {
        app(ManageOrder::class)->clearNeedsCall($order->id);
        app(ManageOrder::class)->markNeedsCall($order->id, 'no_reply');
        app(ManageOrder::class)->markNeedsCall($order->id, 'no_reply'); // already waiting for a call
    });
    expect($events($this->agent))->toBe(['order_needs_call']);

    // the order's owner comes before the chat's
    inWs($this->ws, fn () => Order::query()->whereKey($order->id)->update(['owner_id' => $this->supervisor['user']->id]));
    inWs($this->ws, fn () => app(ManageOrder::class)->depositPaid($order->id, 15000, null, 'whatsapp'));
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications?kind=order')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event', 'deposit_paid')->assertJsonPath('data.0.data.amount', 15000)->assertJsonPath('data.0.data.currency', 'EGP')->assertJsonPath('data.0.data.order_number', '#NF-2');
    inWs($this->ws, fn () => app(ManageOrder::class)->recordDelivery($order->id, DeliveryStatus::Returned, 'courier:fake'));
    expect($events($this->supervisor))->toBe(['order_refused', 'deposit_paid'])->and($events($this->agent))->toBe(['order_needs_call']);

    // whoever recorded the transfer isn't told about it
    $mine = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('NF-3')));
    inWs($this->ws, fn () => Order::query()->whereKey($mine->id)->update(['owner_id' => $this->supervisor['user']->id]));
    inWs($this->ws, fn () => app(ManageOrder::class)->depositPaid($mine->id, 100, $this->supervisor['user']->id));
    expect($events($this->supervisor))->toHaveCount(2);
});

it('never tells people about the call they asked for or the refusal they entered themselves', function (): void {
    config(['trik.features.call_queue' => 'all']);
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('NF-9')));
    inWs($this->ws, fn () => Order::query()->whereKey($order->id)->update(['owner_id' => $this->agent['user']->id]));
    $told = fn (string $event): int => inWs($this->ws, fn () => Notification::query()->where('user_id', $this->agent['user']->id)->where('event', $event)->count());

    inWs($this->ws, fn () => app(ConfirmationEngine::class)->callNow($order->id, $this->agent['user']->id));
    expect($told('order_needs_call'))->toBe(0);
    inWs($this->ws, function () use ($order): void {
        app(ManageOrder::class)->clearNeedsCall($order->id);
        app(ManageOrder::class)->markNeedsCall($order->id, 'team_request', $this->supervisor['user']->id); // someone else asked
    });
    expect($told('order_needs_call'))->toBe(1);

    foreach ([OrderStatus::Confirmed, OrderStatus::Shipped, OrderStatus::Returned] as $to) {
        inWs($this->ws, fn () => app(ManageOrder::class)->moveById($order->id, $to, $this->agent['user']->id, 'agent'));
    }
    expect($told('order_refused'))->toBe(0);
});

it('tells the assignee about a reply on Messenger, Instagram and the website chat too', function (): void {
    [$identity, $conversation] = inWs($this->ws, function (): array {
        [$account, $identity] = [(string) Str::uuid7(), (string) Str::uuid7()];
        DB::table('channels_accounts')->insert(['id' => $account, 'workspace_id' => $this->ws, 'kind' => 'messenger', 'external_id' => '1001', 'name' => 'Page', 'settings' => '{}', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('channels_identities')->insert(['id' => $identity, 'workspace_id' => $this->ws, 'account_id' => $account, 'channel' => 'messenger', 'external_id' => 'p1', 'name' => 'P', 'created_at' => now(), 'updated_at' => now()]);

        return [$identity, Conversation::factory()->create(['contact_id' => null, 'identity_id' => $identity, 'channel' => 'messenger'])->id];
    });
    $log = fn (string $direction) => inWs($this->ws, fn () => app(RecordChannelActivity::class)->record($this->ws, [new ChannelActivity($identity, 'messenger', $direction, now()->toDateTimeImmutable(), 'text', 'hi', false, $direction === 'out' ? $this->agent['user']->id : null)]));
    $told = fn (): int => inWs($this->ws, fn () => Notification::query()->where('event', 'customer_replied')->count());
    $log('in');
    expect($told())->toBe(0); // nobody's conversation

    inWs($this->ws, fn () => Conversation::query()->whereKey($conversation)->update(['assignee_id' => $this->agent['user']->id]));
    $log('out');
    expect($told())->toBe(0); // the team wrote, not the customer
    $log('in');
    $log('in');
    expect($told())->toBe(1);
    inboxAs($this->agent['headers'])->getJson('/v1/notifications?kind=assignment')->assertOk()->assertJsonPath('data.0.event', 'customer_replied')
        ->assertJsonPath('data.0.target', ['type' => 'conversation', 'id' => $conversation]);
});

it('tells the assignee once that their customer replied, until they read it', function (): void {
    $write = fn (string $id) => deliver($this->box['number'], customerWrites(id: $id, pnid: $this->box['number']->external_id));
    $count = fn (): int => count(inboxAs($this->agent['headers'])->getJson('/v1/notifications')->assertOk()->json('data'));
    $write('wamid.r0');
    expect(inWs($this->ws, fn () => Notification::query()->count()))->toBe(0); // nobody's conversation

    inWs($this->ws, fn () => Conversation::query()->whereKey($this->c)->update(['assignee_id' => $this->agent['user']->id]));
    $write('wamid.r1');
    $write('wamid.r2');
    expect($count())->toBe(1);
    inboxAs($this->agent['headers'])->getJson('/v1/notifications?kind=assignment')->assertJsonPath('data.0.event', 'customer_replied')
        ->assertJsonPath('data.0.target', ['type' => 'conversation', 'id' => $this->c])->assertJsonPath('data.0.data.customer_name', 'Mona');

    inboxAs($this->agent['headers'])->postJson('/v1/notifications/read', ['all' => true])->assertOk();
    $write('wamid.r3');
    expect($count())->toBe(2);

    config(['trik.features.notifications' => 'none']);
    inWs($this->ws, fn () => Notification::query()->update(['read_at' => now()]));
    $write('wamid.r4');
    expect(inWs($this->ws, fn () => Notification::query()->count()))->toBe(2);
});

it('tells whoever made a template that Meta approved it, once', function (): void {
    $template = inWs($this->ws, fn () => ManagedTemplate::query()->create(['number_id' => $this->box['number']->id, 'name' => 'order_reminder_ar', 'language' => 'ar', 'category' => 'utility',
        'status' => 'pending', 'components' => [], 'created_by' => $this->supervisor['user']->id]));
    $status = fn (string $s) => inWs($this->ws, fn () => app(TemplateManager::class)->applyStatus($this->box['number']->id, new TemplateStatusUpdate('', null, 'order_reminder_ar', 'ar', $s)));
    $status('REJECTED');
    $status('APPROVED');
    $status('APPROVED'); // Meta says it again
    $status('PAUSED');
    $status('APPROVED'); // back from a pause: no news
    inboxAs($this->supervisor['headers'])->getJson('/v1/notifications?kind=system')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event', 'template_approved')->assertJsonPath('data.0.target', ['type' => 'template', 'id' => $template->id])
        ->assertJsonPath('data.0.data.template_name', 'order_reminder_ar')->assertJsonPath('data.0.data.language', 'ar');
});

it('tells a task\'s owner when its reminder time comes, once, with the title only for who may see tasks', function (): void {
    config(['trik.features.crm' => 'all']);
    $h = $this->box['headers'];
    $task = inboxAs([...$h, 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/crm/tasks', ['title' => 'Call Mona back', 'due_at' => now()->addHour()->toIso8601String()])->assertCreated()->json('data');
    inWs($this->ws, fn () => DB::table('contacts_tasks')->where('id', $task['id'])->update(['remind_at' => now()->subMinute()]));
    foreach ([1, 2] as $tick) {
        inWs($this->ws, fn () => app(TaskReminders::class)->send([$task['id']]));
    }
    $feed = inboxAs($h)->getJson('/v1/notifications')->assertOk()->json('data');
    $mine = array_values(array_filter($feed, fn (array $n): bool => $n['event'] === 'task_due'));
    expect($mine)->toHaveCount(1)->and($mine[0])->toMatchArray(['kind' => 'system', 'target' => ['type' => 'task', 'id' => $task['id']], 'actor' => null, 'data' => ['task_title' => 'Call Mona back']]);
});

it('tells a person once when a customer\'s reply is also what asks for the call', function (): void {
    $order = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('NF-20')));
    inWs($this->ws, fn () => Conversation::query()->whereKey($this->c)->update(['assignee_id' => $this->agent['user']->id]));
    $events = fn (array $who): array => inWs($this->ws, fn () => Notification::query()->where('user_id', $who['user']->id)->orderBy('id')->pluck('event')->all());
    $write = fn (string $id) => deliver($this->box['number'], customerWrites(id: $id, pnid: $this->box['number']->external_id));
    $needsCall = fn (string $id) => inWs($this->ws, function () use ($id): void {
        app(ManageOrder::class)->clearNeedsCall($id);
        app(ManageOrder::class)->markNeedsCall($id, 'customer_replied');
    });

    $write('wamid.s1');
    $needsCall($order->id);
    expect($events($this->agent))->toBe(['customer_replied']);

    // later it is news again; and the other way round
    $this->travel(6)->minutes();
    $needsCall($order->id);
    expect($events($this->agent))->toBe(['customer_replied', 'order_needs_call']);
    inWs($this->ws, fn () => Notification::query()->update(['read_at' => now()]));
    $write('wamid.s2');
    expect($events($this->agent))->toHaveCount(2);
    $this->travel(6)->minutes();
    $write('wamid.s3');
    expect($events($this->agent))->toBe(['customer_replied', 'order_needs_call', 'customer_replied']);

    // another customer's order, and another person, are told as usual
    $else = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('NF-21', '01099998888')));
    inWs($this->ws, fn () => Order::query()->whereKey($else->id)->update(['owner_id' => $this->agent['user']->id]));
    $needsCall($else->id);
    expect($events($this->agent))->toHaveCount(4);
    inWs($this->ws, fn () => Order::query()->whereKey($order->id)->update(['owner_id' => $this->supervisor['user']->id]));
    $needsCall($order->id);
    expect($events($this->supervisor))->toBe(['order_needs_call']);
});
