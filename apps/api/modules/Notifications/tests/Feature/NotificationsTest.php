<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Notifications\Application\NotificationFeed;
use Modules\Notifications\Infrastructure\Models\Notification;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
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
