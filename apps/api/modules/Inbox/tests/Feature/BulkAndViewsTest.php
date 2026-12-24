<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Workspaces\Domain\WorkspaceRole;

/** Bulk actions (#71) and saved views (#57). */
function bulk(array $headers, array $body): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/inbox/conversations/bulk', $body);
}

beforeEach(function (): void {
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->inbox = inboxWithConversation();
    $this->ws = $this->inbox['workspace'];
    foreach (['201011111111', '201022222222'] as $i => $phone) {
        deliver($this->inbox['number'], customerWrites(from: $phone, id: "wamid.b{$i}", pnid: $this->inbox['number']->external_id));
    }
    $this->ids = inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations')->json('data.*.id');
    $this->agent = teammate($this->ws, WorkspaceRole::Agent);
    $this->supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
});

it('acts on many conversations at once, reporting each and writing the audit log', function (): void {
    $other = inboxWithConversation('Other Store', '201099999999');
    $missing = [...$this->ids, $other['conversation']];

    $results = bulk($this->supervisor['headers'], ['action' => 'assign', 'conversation_ids' => $missing, 'assignee_id' => $this->agent['user']->id])->assertOk()->json('data');
    expect(array_column($results, 'result', 'conversation_id'))->toBe([...array_fill_keys($this->ids, 'ok'), $other['conversation'] => 'not_found'])
        ->and(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations?assignee=me')->json('data'))->toHaveCount(3);
    expect(inboxAs($other['headers'])->getJson("/v1/inbox/conversations/{$other['conversation']}")->json('data.assignee_id'))->toBeNull();

    $tag = inboxAs($this->supervisor['headers'])->postJson('/v1/inbox/tags', ['name' => 'Follow up', 'color' => 'blue'])->json('data.id');
    bulk($this->agent['headers'], ['action' => 'tag', 'conversation_ids' => $this->ids, 'tag_ids' => [$tag]])->assertOk()->assertJsonPath('data.*.result', ['ok', 'ok', 'ok']);
    bulk($this->agent['headers'], ['action' => 'tag', 'conversation_ids' => $this->ids, 'tag_ids' => [$tag]])->assertOk()->assertJsonPath('data.*.result', ['unchanged', 'unchanged', 'unchanged']);
    expect(inboxAs($this->agent['headers'])->getJson("/v1/inbox/conversations?tag={$tag}")->json('data'))->toHaveCount(3);
    bulk($this->agent['headers'], ['action' => 'untag', 'conversation_ids' => [$this->ids[0]], 'tag_ids' => [$tag]])->assertOk()->assertJsonPath('data.0.result', 'ok');
    bulk($this->agent['headers'], ['action' => 'priority', 'conversation_ids' => $this->ids, 'priority' => 'high'])->assertOk();
    bulk($this->agent['headers'], ['action' => 'snooze', 'conversation_ids' => $this->ids, 'preset' => 'tomorrow'])->assertOk();
    expect(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations?snoozed=only&priority=high')->json('data'))->toHaveCount(3);
    bulk($this->agent['headers'], ['action' => 'unsnooze', 'conversation_ids' => $this->ids])->assertOk();
    bulk($this->agent['headers'], ['action' => 'close', 'conversation_ids' => $this->ids])->assertOk()->assertJsonPath('data.*.result', ['ok', 'ok', 'ok']);
    expect(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations')->json('data'))->toBe([]);
    bulk($this->agent['headers'], ['action' => 'reopen', 'conversation_ids' => $this->ids])->assertOk();

    $actions = inboxAs($this->inbox['headers'])->getJson('/v1/workspace/audit?per_page=50')->json('data.*.action');
    expect($actions)->toContain('inbox.bulk_assign', 'inbox.bulk_tag', 'inbox.bulk_untag', 'inbox.bulk_priority', 'inbox.bulk_snooze', 'inbox.bulk_unsnooze', 'inbox.bulk_close', 'inbox.bulk_reopen')
        ->and(collect($this->realtime->sent)->where('data.type', 'conversation.updated')->count())->toBeGreaterThan(10);
});

it('applies the one-at-a-time rules to each conversation', function (): void {
    bulk($this->supervisor['headers'], ['action' => 'assign', 'conversation_ids' => [$this->ids[0]], 'assignee_id' => $this->supervisor['user']->id])->assertOk();

    // an agent takes the unassigned ones, but can't take one from a colleague
    $results = bulk($this->agent['headers'], ['action' => 'assign', 'conversation_ids' => $this->ids, 'assignee_id' => $this->agent['user']->id])->json('data');
    expect(array_column($results, 'result'))->toBe(['error', 'ok', 'ok'])
        ->and($results[0]['code'])->toBe('cannot-assign');
    // nor assign to someone outside the team
    bulk($this->supervisor['headers'], ['action' => 'assign', 'conversation_ids' => [$this->ids[1]], 'assignee_id' => ownerWithWorkspace('x')['user']->id])
        ->assertOk()->assertJsonPath('data.0.code', 'assignee-cannot-view');
    // a closed conversation can't be snoozed
    bulk($this->agent['headers'], ['action' => 'close', 'conversation_ids' => [$this->ids[2]]])->assertOk();
    bulk($this->agent['headers'], ['action' => 'snooze', 'conversation_ids' => [$this->ids[1], $this->ids[2]], 'preset' => 'tomorrow'])
        ->assertOk()->assertJsonPath('data.*.result', ['ok', 'error'])->assertJsonPath('data.1.code', 'conversation-closed');
});

it('checks bulk requests', function (array $body): void {
    bulk($this->agent['headers'], $body)->assertUnprocessable();
})->with([
    'no action' => [['conversation_ids' => [(string) Str::uuid()]]],
    'an unknown action' => [['action' => 'delete', 'conversation_ids' => [(string) Str::uuid()]]],
    'no conversations' => [['action' => 'close', 'conversation_ids' => []]],
    'too many' => [['action' => 'close', 'conversation_ids' => array_map(fn () => (string) Str::uuid(), range(1, 101))]],
    'twice the same' => [['action' => 'close', 'conversation_ids' => ['0193b2a4-1111-7000-8000-000000000001', '0193b2a4-1111-7000-8000-000000000001']]],
    'tag without tags' => [['action' => 'tag', 'conversation_ids' => [(string) Str::uuid()]]],
    'an unknown tag' => [['action' => 'tag', 'conversation_ids' => [(string) Str::uuid()], 'tag_ids' => [(string) Str::uuid()]]],
    'snooze without a time' => [['action' => 'snooze', 'conversation_ids' => [(string) Str::uuid()]]],
    'assign without an assignee' => [['action' => 'assign', 'conversation_ids' => [(string) Str::uuid()]]],
    'a bad priority' => [['action' => 'priority', 'conversation_ids' => [(string) Str::uuid()], 'priority' => 'max']],
]);

it('needs the reply permission and an idempotency key', function (): void {
    bulk(teammate($this->ws, WorkspaceRole::ReadOnly)['headers'], ['action' => 'close', 'conversation_ids' => $this->ids])->assertForbidden();
    inboxAs($this->agent['headers'])->postJson('/v1/inbox/conversations/bulk', ['action' => 'close', 'conversation_ids' => $this->ids])->assertStatus(400);
});

it("saves each person's views, theirs alone", function (): void {
    $view = inboxAs($this->agent['headers'])->postJson('/v1/inbox/views', ['name' => 'Urgent mine', 'filters' => ['assignee' => 'me', 'priority' => 'urgent,high', 'unread' => true]])
        ->assertCreated()->json('data');
    expect($view['filters'])->toEqual(['assignee' => 'me', 'priority' => 'urgent,high', 'unread' => true]);
    inboxAs($this->agent['headers'])->postJson('/v1/inbox/views', ['name' => 'urgent MINE', 'filters' => []])->assertConflict()->assertJsonPath('code', 'view-exists');
    inboxAs($this->agent['headers'])->postJson('/v1/inbox/views', ['name' => 'All', 'filters' => []])->assertCreated()->assertJsonPath('data.filters', []);

    expect(inboxAs($this->agent['headers'])->getJson('/v1/inbox/views')->json('data.*.name'))->toBe(['All', 'Urgent mine'])
        ->and(inboxAs($this->supervisor['headers'])->getJson('/v1/inbox/views')->json('data'))->toBe([]);
    inboxAs($this->supervisor['headers'])->patchJson("/v1/inbox/views/{$view['id']}", ['name' => 'x'])->assertNotFound();
    inboxAs($this->supervisor['headers'])->deleteJson("/v1/inbox/views/{$view['id']}")->assertNotFound();

    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/views/{$view['id']}", ['filters' => ['snoozed' => 'only']])->assertOk()->assertJsonPath('data.filters', ['snoozed' => 'only']);
    inboxAs($this->agent['headers'])->deleteJson("/v1/inbox/views/{$view['id']}")->assertNoContent();
});

it('checks saved filters like the list does', function (array $filters): void {
    inboxAs($this->agent['headers'])->postJson('/v1/inbox/views', ['name' => 'x', 'filters' => $filters])->assertUnprocessable();
})->with([
    'an unknown filter' => [['sql' => 'drop table']],
    'a bad assignee' => [['assignee' => 'everyone']],
    'a bad priority' => [['priority' => 'max']],
    'a bad status' => [['status' => 'gone']],
    'a bad flag' => [['unread' => 'maybe']],
    'a short search' => [['q' => 'a']],
]);

it('keeps the list\'s order with a saved view', function (): void {
    $h = $this->agent['headers'];
    $view = inboxAs($h)->postJson('/v1/inbox/views', ['name' => 'Waiting', 'filters' => ['unread' => true], 'sort' => 'oldest_waiting'])->assertCreated()->assertJsonPath('data.sort', 'oldest_waiting')->json('data');
    inboxAs($h)->postJson('/v1/inbox/views', ['name' => 'Plain', 'filters' => []])->assertCreated()->assertJsonPath('data.sort', 'newest');
    inboxAs($h)->patchJson("/v1/inbox/views/{$view['id']}", ['name' => 'Waiting longest'])->assertOk()->assertJsonPath('data.sort', 'oldest_waiting');
    inboxAs($h)->patchJson("/v1/inbox/views/{$view['id']}", ['sort' => 'newest'])->assertOk()->assertJsonPath('data.sort', 'newest');
    inboxAs($h)->patchJson("/v1/inbox/views/{$view['id']}", ['sort' => 'random'])->assertUnprocessable();
});

it('keeps at most 20 views per person', function (): void {
    for ($i = 1; $i <= 20; $i++) {
        inboxAs($this->agent['headers'])->postJson('/v1/inbox/views', ['name' => "v{$i}", 'filters' => []])->assertCreated();
    }
    inboxAs($this->agent['headers'])->postJson('/v1/inbox/views', ['name' => 'v21', 'filters' => []])->assertUnprocessable()->assertJsonPath('code', 'too-many-views');
});

it('moves many conversations to a team, with the one-at-a-time rules (#553)', function (): void {
    $team = inboxAs($this->inbox['headers'])->postJson('/v1/team/teams', ['name' => 'Returns'])->assertCreated()->json('data.id');
    bulk($this->supervisor['headers'], ['action' => 'assign', 'conversation_ids' => [$this->ids[0]], 'assignee_id' => $this->supervisor['user']->id])->assertOk();

    // an agent moves the unassigned ones; moving a colleague's conversation is assigning it (cannot-assign)
    $results = bulk($this->agent['headers'], ['action' => 'team', 'conversation_ids' => $this->ids, 'team_id' => $team])->assertOk()->json('data');
    expect(array_column($results, 'result', 'conversation_id'))->toBe([$this->ids[0] => 'error', $this->ids[1] => 'ok', $this->ids[2] => 'ok'])
        ->and($results[0]['code'])->toBe('cannot-assign')
        ->and(inboxAs($this->agent['headers'])->getJson("/v1/inbox/conversations?team={$team}")->json('data'))->toHaveCount(2);
    bulk($this->agent['headers'], ['action' => 'team', 'conversation_ids' => [$this->ids[1]], 'team_id' => $team])->assertOk()->assertJsonPath('data.0.result', 'unchanged');
    bulk($this->supervisor['headers'], ['action' => 'team', 'conversation_ids' => $this->ids, 'team_id' => null])->assertOk()->assertJsonPath('data.*.result', ['unchanged', 'ok', 'ok']);

    // checked once for the whole request: a team of another workspace, a missing field, someone who can't reply
    $elsewhere = inboxWithConversation('Other Store', '201099999999');
    $otherTeam = inboxAs($elsewhere['headers'])->postJson('/v1/team/teams', ['name' => 'Theirs'])->assertCreated()->json('data.id');
    bulk($this->agent['headers'], ['action' => 'team', 'conversation_ids' => $this->ids, 'team_id' => $otherTeam])->assertUnprocessable()->assertJsonStructure(['errors' => ['team_id']]);
    bulk($this->agent['headers'], ['action' => 'team', 'conversation_ids' => $this->ids])->assertUnprocessable();
    bulk(teammate($this->ws, WorkspaceRole::ReadOnly)['headers'], ['action' => 'team', 'conversation_ids' => $this->ids, 'team_id' => $team])->assertForbidden();
    expect(inboxAs($this->inbox['headers'])->getJson('/v1/workspace/audit?per_page=50')->json('data.*.action'))->toContain('inbox.bulk_team');
});
