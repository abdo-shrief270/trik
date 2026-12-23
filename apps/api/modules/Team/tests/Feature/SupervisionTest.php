<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Team\Application\Activity;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;
use Tests\TestCase;

/** Supervision (WP27): live view, take-over and coaching (#277), quality (#278), targets (#279), activity (#280). */
beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->rt = new RecordingRealtime;
    app()->instance(Realtime::class, $this->rt);
    $this->inbox = inboxWithConversation();
    $this->ws = $this->inbox['workspace'];
    $this->h = $this->inbox['headers'];
    $this->conv = $this->inbox['conversation'];
    $this->agent = teammate($this->ws, WorkspaceRole::Agent);
    $this->sup = teammate($this->ws, WorkspaceRole::Supervisor);
});

function supIdem(array $headers): Illuminate\Testing\TestCase|TestCase
{
    return inboxAs($headers)->withHeader('Idempotency-Key', (string) Str::uuid());
}

it('shows the live view, takes over and reassigns with audit and real-time events', function (): void {
    inboxAs($this->h)->patchJson("/v1/inbox/conversations/{$this->conv}", ['assignee_id' => $this->agent['user']->id])->assertOk();

    $live = inboxAs($this->sup['headers'])->getJson('/v1/team/supervision/live')->assertOk()->json('data');
    $row = collect($live['agents'])->firstWhere('user_id', $this->agent['user']->id);
    expect($row['open_conversations'])->toBe(1)->and($row['awaiting_reply'])->toBe(1)->and($live['queue']['unassigned'])->toBe(0);

    inboxAs($this->sup['headers'])->postJson("/v1/team/supervision/conversations/{$this->conv}/take-over")->assertOk()
        ->assertJsonPath('data.previous_assignee_id', $this->agent['user']->id)->assertJsonPath('data.assignee_id', $this->sup['user']->id);
    $told = collect($this->rt->sent)->first(fn (array $m) => ($m['data']['type'] ?? null) === 'conversation.taken_over');
    expect($told['channel'])->toBe('user:'.$this->agent['user']->id);
    expect(inWs($this->ws, fn () => DB::connection('pgsql')->table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'team.conversation_taken_over')->count()))->toBe(1);

    inboxAs($this->sup['headers'])->postJson("/v1/team/supervision/conversations/{$this->conv}/reassign", ['assignee_id' => null])->assertOk()->assertJsonPath('data.assignee_id', null);
    inboxAs($this->sup['headers'])->getJson('/v1/team/supervision/live')->assertOk()->assertJsonPath('data.queue.unassigned', 1);

    inboxAs($this->agent['headers'])->getJson('/v1/team/supervision/live')->assertForbidden();
    inboxAs($this->agent['headers'])->postJson("/v1/team/supervision/conversations/{$this->conv}/take-over")->assertForbidden();
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->postJson("/v1/team/supervision/conversations/{$this->conv}/take-over")->assertNotFound();
    inboxAs($this->sup['headers'])->postJson("/v1/team/supervision/conversations/{$this->conv}/reassign", ['assignee_id' => $other['user']->id])->assertUnprocessable();
});

it('keeps coaching notes private between supervisors and the agent', function (): void {
    $note = supIdem($this->sup['headers'])->postJson("/v1/team/supervision/agents/{$this->agent['user']->id}/notes", ['body' => 'Greet by name', 'conversation_id' => $this->conv])
        ->assertCreated()->json('data');
    expect(collect($this->rt->sent)->firstWhere('data.type', 'coaching_note.created')['channel'])->toBe('user:'.$this->agent['user']->id);

    inboxAs($this->agent['headers'])->getJson('/v1/team/me/coaching-notes')->assertOk()->assertJsonPath('data.0.body', 'Greet by name');
    inboxAs($this->agent['headers'])->getJson("/v1/team/supervision/agents/{$this->agent['user']->id}/notes")->assertForbidden();
    inboxAs($this->h)->getJson("/v1/team/supervision/agents/{$this->agent['user']->id}/notes")->assertOk()->assertJsonCount(1, 'data');
    $other = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($other['headers'])->getJson('/v1/team/me/coaching-notes')->assertOk()->assertJsonCount(0, 'data');

    inboxAs($this->h)->deleteJson("/v1/team/supervision/notes/{$note['id']}")->assertForbidden(); // only the author
    $outsider = ownerWithWorkspace('Other');
    inboxAs($outsider['headers'])->deleteJson("/v1/team/supervision/notes/{$note['id']}")->assertNotFound();
    supIdem($outsider['headers'])->postJson("/v1/team/supervision/agents/{$this->agent['user']->id}/notes", ['body' => 'x'])->assertUnprocessable();
    inboxAs($this->sup['headers'])->deleteJson("/v1/team/supervision/notes/{$note['id']}")->assertNoContent();
});

it('scores reviews against a checklist and averages them over time', function (): void {
    $list = inboxAs($this->sup['headers'])->postJson('/v1/team/quality/checklists', ['name' => 'Chat basics', 'items' => [
        ['key' => 'greeting', 'label' => 'Greets', 'weight' => 1], ['key' => 'confirm', 'label' => 'Confirms the address', 'weight' => 3],
    ]])->assertCreated()->json('data');

    $r = supIdem($this->sup['headers'])->postJson('/v1/team/quality/reviews', ['checklist_id' => $list['id'], 'agent_id' => $this->agent['user']->id, 'conversation_id' => $this->conv,
        'answers' => ['greeting' => true, 'confirm' => false]])->assertCreated()->json('data');
    expect($r['score'])->toBe(25);
    supIdem($this->sup['headers'])->postJson('/v1/team/quality/reviews', ['checklist_id' => $list['id'], 'agent_id' => $this->agent['user']->id,
        'answers' => ['greeting' => null, 'confirm' => true]])->assertCreated()->assertJsonPath('data.score', 100);
    supIdem($this->sup['headers'])->postJson('/v1/team/quality/reviews', ['checklist_id' => $list['id'], 'agent_id' => $this->agent['user']->id, 'answers' => ['nope' => true]])->assertUnprocessable();
    supIdem($this->sup['headers'])->postJson('/v1/team/quality/reviews', ['checklist_id' => $list['id'], 'agent_id' => $this->sup['user']->id, 'answers' => ['greeting' => true]])->assertUnprocessable();

    $scores = inboxAs($this->sup['headers'])->getJson('/v1/team/quality/scores?interval=month')->assertOk()->json('data');
    expect($scores)->toHaveCount(1)->and($scores[0]['reviews'])->toBe(2)->and($scores[0]['average'])->toEqual(62.5);
    inboxAs($this->agent['headers'])->getJson('/v1/team/me/quality-reviews')->assertOk()->assertJsonCount(2, 'data');
    supIdem($this->agent['headers'])->postJson('/v1/team/quality/reviews', ['checklist_id' => $list['id'], 'agent_id' => $this->sup['user']->id, 'answers' => ['greeting' => true]])->assertForbidden();

    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->putJson("/v1/team/quality/checklists/{$list['id']}", ['name' => 'x', 'items' => [['key' => 'a', 'label' => 'A']]])->assertNotFound();
});

it('reports targets, results and commission per agent and month', function (): void {
    $month = now()->format('Y-m');
    $order = inWs($this->ws, fn () => DB::table('orders_orders')->insertGetId([
        'id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'contact_id' => DB::table('contacts_contacts')->value('id'), 'source' => 'manual', 'number' => '#1',
        'status' => 'delivered', 'total' => 200_000, 'currency' => 'EGP', 'customer_phone' => '201012345678', 'placed_at' => now(), 'delivered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]));
    inWs($this->ws, fn () => DB::table('orders_events')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'order_id' => $order, 'type' => 'status_changed',
        'actor_id' => $this->agent['user']->id, 'data' => json_encode(['from' => 'pending', 'to' => 'confirmed']), 'created_at' => now()]));

    inboxAs($this->h)->putJson("/v1/team/targets/{$this->agent['user']->id}/{$month}", ['confirmed_orders' => 4, 'delivered_orders' => 2, 'commission_per_delivered' => 1_000, 'commission_rate_bp' => 100])
        ->assertOk()->assertJsonPath('data.results.confirmed_orders', 1)->assertJsonPath('data.results.delivered_orders', 1)
        ->assertJsonPath('data.progress.delivered_orders', 0.5)->assertJsonPath('data.commission.amount', 1_000 + 2_000);
    inboxAs($this->sup['headers'])->getJson("/v1/team/targets?month={$month}")->assertOk()->assertJsonPath('data.0.user_id', $this->agent['user']->id);
    inboxAs($this->agent['headers'])->getJson('/v1/team/me/targets')->assertOk()->assertJsonPath('data.targets.confirmed_orders', 4);
    inboxAs($this->sup['headers'])->putJson("/v1/team/targets/{$this->agent['user']->id}/{$month}", ['confirmed_orders' => 1])->assertForbidden();
    inboxAs($this->agent['headers'])->getJson('/v1/team/targets')->assertForbidden();
    inboxAs($this->h)->getJson('/v1/team/targets?month=2026-13')->assertUnprocessable();
    $other = ownerWithWorkspace('Other');
    inboxAs($this->h)->putJson("/v1/team/targets/{$other['user']->id}/{$month}", ['confirmed_orders' => 1])->assertUnprocessable();
});

it('counts active minutes from the heartbeat only while supervision is on', function (): void {
    $this->travelTo(now()->setTime(10, 0));
    inboxAs($this->agent['headers'])->postJson('/v1/team/agents/me/heartbeat')->assertOk();
    $this->travel(1)->minutes();
    inboxAs($this->agent['headers'])->postJson('/v1/team/agents/me/heartbeat')->assertOk();
    $this->travel(2)->minutes();
    inboxAs($this->agent['headers'])->postJson('/v1/team/agents/me/heartbeat')->assertOk();
    $this->travel(30)->minutes(); // away: the gap doesn't count
    inboxAs($this->agent['headers'])->postJson('/v1/team/agents/me/heartbeat')->assertOk();
    // more heartbeats in the same minute (two tabs, or sent on purpose) add nothing
    for ($i = 0; $i < 3; $i++) {
        $this->travel(10)->seconds();
        inboxAs($this->agent['headers'])->postJson('/v1/team/agents/me/heartbeat')->assertOk();
    }

    $mine = inboxAs($this->agent['headers'])->getJson('/v1/team/me/activity')->assertOk()->json('data');
    expect($mine)->toHaveCount(1)->and($mine[0]['active_minutes'])->toBe(5);
    inboxAs($this->sup['headers'])->getJson('/v1/team/activity')->assertOk()->assertJsonCount(1, 'data');
    inboxAs($this->agent['headers'])->getJson('/v1/team/activity')->assertForbidden();

    config(['trik.features.supervision' => 'none']);
    $this->travel(1)->minutes();
    inboxAs($this->agent['headers'])->postJson('/v1/team/agents/me/heartbeat')->assertOk();
    expect(inWs($this->ws, fn () => DB::table('team_activity_days')->value('active_minutes')))->toBe(5);
    inboxAs($this->sup['headers'])->getJson('/v1/team/activity')->assertNotFound();
});

it('prunes activity past the retention in batches', function (): void {
    $rows = [];
    foreach (range(1, 7) as $i) {
        $rows[] = ['workspace_id' => $this->ws, 'user_id' => $this->agent['user']->id, 'day' => now()->subDays(200 + $i)->toDateString(),
            'first_seen_at' => now(), 'last_seen_at' => now(), 'active_minutes' => 1];
    }
    $rows[] = ['workspace_id' => $this->ws, 'user_id' => $this->agent['user']->id, 'day' => now()->subDays(3)->toDateString(), 'first_seen_at' => now(), 'last_seen_at' => now(), 'active_minutes' => 1];
    inWs($this->ws, fn () => DB::table('team_activity_days')->insert($rows));

    $db = shardOf($this->ws);
    $db->statement('set role "'.$db->scalar('select session_user').'"');
    $pruned = Activity::prune($db, 180, 3);
    $db->statement('set role "'.config('database.connections.pgsql.role').'"');
    expect($pruned)->toBe(7)->and(inWs($this->ws, fn () => DB::table('team_activity_days')->count()))->toBe(1);
});

it('refuses to reassign over somebody who picked the chat up meanwhile', function (): void {
    $other = teammate($this->ws, WorkspaceRole::Agent);
    $url = "/v1/team/supervision/conversations/{$this->conv}/reassign";
    $patch = fn (array $headers, array $body) => inboxAs($headers)->patchJson("/v1/inbox/conversations/{$this->conv}", $body);
    [$a, $b] = [$this->agent['user']->id, $other['user']->id];

    // both saw it with nobody: the first takes it, the second is told
    $patch($this->agent['headers'], ['assignee_id' => $a, 'expected_user_id' => null])->assertOk()->assertJsonPath('data.assignee_id', $a);
    $patch($other['headers'], ['assignee_id' => $b, 'expected_user_id' => null, 'priority' => 'high'])->assertConflict()->assertJsonPath('code', 'assignee-changed')->assertJsonPath('current.assignee_id', $a);
    inboxAs($this->sup['headers'])->postJson($url, ['assignee_id' => $b, 'expected_user_id' => null])->assertConflict()->assertJsonPath('code', 'assignee-changed');
    inboxAs($this->sup['headers'])->postJson($url, ['assignee_id' => $b, 'expected_user_id' => $a])->assertOk()->assertJsonPath('data.previous_assignee_id', $a);
    inboxAs($this->sup['headers'])->postJson($url, ['assignee_id' => $a])->assertOk(); // not sent: as before
    $patch($this->sup['headers'], ['expected_user_id' => $b, 'priority' => 'high'])->assertOk(); // nothing is assigned
});
