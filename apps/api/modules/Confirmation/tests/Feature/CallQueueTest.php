<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Confirmation\Application\CallQueue;
use Modules\Confirmation\Domain\CallPriority;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/*
 * The call queue (#193): every order that needs a person, ordered by value, risk and waiting; one agent per call.
 * Orders get there through the risk action "call" (a first order scores 35).
 */
beforeEach(function (): void {
    config(['trik.features.risk' => 'all', 'trik.features.risk_actions' => 'all', 'trik.features.call_queue' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->s = confirmationWorkspace('Call Store', ['risk_actions' => ['call_at' => 30], 'calls' => ['retry_minutes' => 30, 'max_attempts' => 2]]);
    $this->ws = $this->s['ws'];
    $this->small = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('Q-1', '01011111112', price: 20000)));
    $this->big = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('Q-2', '01022222223', price: 400000)));
    $this->a = teammate($this->ws, WorkspaceRole::ConfirmationAgent);
    $this->b = teammate($this->ws, WorkspaceRole::Agent);
});

function callAs(array $member): TestCase
{
    app(PermissionGate::class)->forget();

    return inboxAs($member['headers']);
}

function callOf(string $ws, string $orderId): Call
{
    return inWs($ws, fn (): Call => Call::query()->where('order_id', $orderId)->sole());
}

it('lists the queue by priority, and hands two agents two different calls', function (): void {
    $list = callAs($this->a)->getJson('/v1/calls')->assertOk();
    expect(array_column($list->json('data'), 'order'))->toHaveCount(2)
        ->and($list->json('data.0.order.id'))->toBe($this->big->id) // the bigger order first
        ->and($list->json('data.0.order.phone'))->toBe('201022222223')
        ->and($list->json('data.0.reason'))->toBe('risk_call')
        ->and($list->json('meta.due'))->toBe(2);

    $first = callAs($this->a)->postJson('/v1/calls/next')->assertOk()->assertJsonPath('data.mine', true)->json('data');
    $second = callAs($this->b)->postJson('/v1/calls/next')->assertOk()->json('data');
    expect($first['order']['id'])->toBe($this->big->id)->and($second['order']['id'])->toBe($this->small->id);
    // B asks again: B's own call comes back (never A's); a third agent finds nothing free
    callAs($this->b)->postJson('/v1/calls/next')->assertOk()->assertJsonPath('data.order.id', $this->small->id);
    callAs(teammate($this->ws, WorkspaceRole::Agent))->postJson('/v1/calls/next')->assertNoContent();
    expect(callAs($this->a)->getJson('/v1/calls?scope=mine')->json('data.0.order.id'))->toBe($this->big->id);
});

it('never lets two agents call the same customer', function (): void {
    $call = callOf($this->ws, $this->big->id);
    callAs($this->a)->postJson("/v1/calls/{$call->id}/claim")->assertOk();
    callAs($this->b)->postJson("/v1/calls/{$call->id}/claim")->assertStatus(409)->assertJsonPath('code', 'call-claimed');
    callAs($this->b)->postJson("/v1/calls/{$call->id}/dial")->assertStatus(409)->assertJsonPath('code', 'call-not-claimed');
    callAs($this->b)->postJson("/v1/calls/{$call->id}/outcome", ['outcome' => 'confirmed'])->assertStatus(409);
    callAs($this->b)->postJson("/v1/calls/{$call->id}/release")->assertStatus(409);
    expect(inWs($this->ws, fn () => Order::query()->find($this->big->id)->status->value))->toBe('new'); // no template went out: it waits for the call

    // an expired claim is free again
    inWs($this->ws, fn () => Call::query()->whereKey($call->id)->update(['claimed_until' => now()->subMinute()]));
    callAs($this->b)->postJson("/v1/calls/{$call->id}/claim")->assertOk()->assertJsonPath('data.mine', true);
    callAs($this->a)->postJson("/v1/calls/{$call->id}/dial")->assertStatus(409);
});

it('records each outcome: retries, a call-back time, unreachable, confirmed and cancelled', function (): void {
    $big = callOf($this->ws, $this->big->id);
    $claim = fn () => callAs($this->a)->postJson("/v1/calls/{$big->id}/claim")->assertOk();

    $claim();
    callAs($this->a)->postJson("/v1/calls/{$big->id}/outcome", ['outcome' => 'no_answer'])->assertOk()
        ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.attempts', 1);
    expect(callOf($this->ws, $this->big->id)->due_at->diffInMinutes(now(), true))->toBeGreaterThan(29);

    $claim();
    callAs($this->a)->postJson("/v1/calls/{$big->id}/outcome", ['outcome' => 'call_back'])->assertStatus(422);
    callAs($this->a)->postJson("/v1/calls/{$big->id}/outcome", ['outcome' => 'call_back', 'callback_at' => now()->addDays(20)->toIso8601String()])->assertStatus(422);
    callAs($this->a)->postJson("/v1/calls/{$big->id}/outcome", ['outcome' => 'call_back', 'callback_at' => now()->addHours(3)->toIso8601String(), 'note' => 'at work'])
        ->assertOk()->assertJsonPath('data.last_outcome', 'call_back');

    $claim();
    callAs($this->a)->postJson("/v1/calls/{$big->id}/outcome", ['outcome' => 'no_answer'])->assertOk()
        ->assertJsonPath('data.status', 'done')->assertJsonPath('data.last_outcome', 'unreachable'); // max_attempts: 2... 3 tries

    $small = callOf($this->ws, $this->small->id);
    callAs($this->b)->postJson("/v1/calls/{$small->id}/claim")->assertOk();
    callAs($this->b)->postJson("/v1/calls/{$small->id}/outcome", ['outcome' => 'confirmed'])->assertOk()->assertJsonPath('data.status', 'done');
    expect(inWs($this->ws, fn () => Order::query()->find($this->small->id)))->status->value->toBe('confirmed')
        ->needs_call_at->toBeNull();
    callAs($this->b)->postJson("/v1/calls/{$small->id}/claim")->assertStatus(409)->assertJsonPath('code', 'call-closed');

    $attempts = callAs($this->a)->getJson("/v1/orders/{$this->big->id}/attempts")->assertOk()->json('data');
    expect(array_column($attempts, 'outcome'))->toContain('no_answer', 'call_back', 'risk_call');
});

it('cancels or marks a fake order from the call', function (string $outcome, string $reason): void {
    $call = callOf($this->ws, $this->small->id);
    callAs($this->a)->postJson("/v1/calls/{$call->id}/claim")->assertOk();
    callAs($this->a)->postJson("/v1/calls/{$call->id}/outcome", ['outcome' => $outcome, 'reason_code' => $outcome === 'cancelled' ? 'price' : null])->assertOk();
    expect(inWs($this->ws, fn () => Order::query()->find($this->small->id)->status->value))->toBe('cancelled');
    $change = inWs($this->ws, fn () => DB::table('orders_events')->where('order_id', $this->small->id)->where('type', 'status_changed')->where('data->to', 'cancelled')->value('data')); // not by time: same-second events tie
    expect(json_decode((string) $change, true))->toMatchArray(['to' => 'cancelled', 'reason_code' => $reason, 'channel' => 'call']);
})->with([['cancelled', 'price'], ['refused', 'fake']]);

it('shows masked phones to agents without contacts.pii.view and lets them dial only the call they hold, audited', function (): void {
    $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Caller', 'permissions' => ['confirmation.calls.work', 'orders.orders.view']]));
    $caller = teammate($this->ws, WorkspaceRole::Agent);
    inWs($this->ws, fn () => WorkspaceMember::query()->where('user_id', $caller['user']->id)->update(['role' => 'custom', 'custom_role_id' => $role->id]));

    $list = callAs($caller)->getJson('/v1/calls')->assertOk();
    expect($list->json('data.0.order.phone'))->not->toContain('22222223')->not->toBe('201022222223');
    $call = callOf($this->ws, $this->big->id);
    callAs($caller)->postJson("/v1/calls/{$call->id}/dial")->assertStatus(409);
    callAs($caller)->postJson("/v1/calls/{$call->id}/claim")->assertOk()->assertJsonPath('data.order.phone', fn (string $p) => ! str_contains($p, '22222223'));
    callAs($caller)->postJson("/v1/calls/{$call->id}/dial")->assertOk()->assertJsonPath('data.tel', 'tel:+201022222223');

    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'orders.call_dialled')->count()))->toBe(1);
    // an agent who sees phones anyway is not audited for dialling
    callAs($this->a)->postJson('/v1/calls/'.callOf($this->ws, $this->small->id)->id.'/claim')->assertOk();
    callAs($this->a)->postJson('/v1/calls/'.callOf($this->ws, $this->small->id)->id.'/dial')->assertOk();
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'orders.call_dialled')->count()))->toBe(1);
});

it('limits how many numbers one person can dial', function (): void {
    $call = callOf($this->ws, $this->big->id);
    callAs($this->a)->postJson("/v1/calls/{$call->id}/claim")->assertOk();
    RateLimiter::clear('call-dial:'.$this->ws.':'.$this->a['user']->id);
    for ($i = 0; $i < 30; $i++) {
        callAs($this->a)->postJson("/v1/calls/{$call->id}/dial")->assertOk();
    }
    callAs($this->a)->postJson("/v1/calls/{$call->id}/dial")->assertStatus(429)->assertJsonPath('code', 'too-many-dials');
    RateLimiter::clear('call-dial:'.$this->ws.':'.$this->a['user']->id);
});

it('keeps other workspaces, other roles and other teams out', function (): void {
    $call = callOf($this->ws, $this->big->id);
    $other = ownerWithWorkspace('Other');
    config(['trik.features.call_queue' => 'all']);
    foreach (['claim', 'release', 'dial', 'outcome'] as $action) {
        inboxAs($other['headers'])->postJson("/v1/calls/{$call->id}/{$action}", ['outcome' => 'confirmed'])->assertNotFound();
    }
    expect(inboxAs($other['headers'])->getJson('/v1/calls')->assertOk()->json('data'))->toBe([]);
    // another workspace's header with this workspace's id: not a member
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->getJson('/v1/calls')->assertForbidden();

    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    callAs($marketer)->getJson('/v1/calls')->assertForbidden();
    callAs(teammate($this->ws, WorkspaceRole::ReadOnly))->postJson("/v1/calls/{$call->id}/claim")->assertForbidden();

    // the queue belongs to a team: others are turned away (the people who manage the settings are not)
    $team = inboxAs($this->s['owner']['headers'])->postJson('/v1/team/teams', ['name' => 'Callers', 'member_ids' => [$this->a['user']->id]])->assertCreated()->json('data.id');
    inboxAs($this->s['owner']['headers'])->putJson('/v1/confirmation/settings', ['calls' => ['team_id' => $team]])->assertOk();
    callAs($this->b)->getJson('/v1/calls')->assertForbidden()->assertJsonPath('code', 'not-in-call-team');
    callAs($this->a)->getJson('/v1/calls')->assertOk();
    inboxAs($this->s['owner']['headers'])->getJson('/v1/calls')->assertOk();

    config(['trik.features.call_queue' => 'none']);
    callAs($this->a)->getJson('/v1/calls')->assertNotFound();
});

it('ranks in SQL exactly as in PHP', function (): void {
    inWs($this->ws, function (): void {
        Call::query()->whereKey(callOf($this->ws, $this->small->id)->id)->update(['queued_at' => now()->subHours(2), 'risk_score' => 77]);
        foreach (Call::query()->selectRaw('*, '.CallQueue::PRIORITY_SQL.' as priority')->get() as $c) {
            $php = CallPriority::of($c->order_total, $c->risk_score, now()->getTimestamp() - $c->queued_at->getTimestamp(), $c->last_outcome === 'call_back' && ! $c->due_at->isFuture());
            expect((int) $c->priority)->toBe($php);
        }
    });
});

it('puts a call outside working hours at the next opening (#544)', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-18 22:00', new DateTimeZone('Africa/Cairo'))); // a Friday night
    // the two calls of beforeEach were queued at the real time: due an hour before this Friday night
    inWs($this->ws, fn () => Call::query()->whereKey([callOf($this->ws, $this->small->id)->id, callOf($this->ws, $this->big->id)->id])->update(['due_at' => now()->subHour()]));
    $day = [['from' => '09:00', 'to' => '17:00']];
    inboxAs($this->s['owner']['headers'])->patchJson('/v1/team/rules', ['hours' => ['enabled' => true, 'days' => ['sat' => $day, 'sun' => $day]]])->assertOk();

    $late = inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('Q-3', '01033333334')));
    $due = callOf($this->ws, $late->id)->due_at;
    expect($due->toIso8601String())->toBe((new DateTimeImmutable('2026-12-19 09:00', new DateTimeZone('Africa/Cairo')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:sP'))
        ->and(callAs($this->a)->getJson('/v1/calls')->json('meta.due'))->toBe(2); // the late one isn't due yet
    callAs($this->a)->getJson('/v1/calls?scope=all')->assertJsonCount(3, 'data');
});
