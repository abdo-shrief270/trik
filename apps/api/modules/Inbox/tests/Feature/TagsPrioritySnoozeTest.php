<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Modules\Inbox\Application\WakeSnoozed;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Domain\WorkspaceRole;

/** Tags and priority (#68), snooze (#67). */

/**
 * What inbox:wake-snoozed does on each shard. Its owner connection can't see the test's uncommitted rows, so the
 * workspace's own connection reads as the owner for a moment (inside the test's transaction), then wakes as the app.
 */
function wakeSnoozed(string $ws): int
{
    $db = shardOf($ws);
    $appRole = (string) config('database.connections.pgsql.role');
    $db->statement('set role "'.$db->scalar('select session_user').'"');
    $due = app(WakeSnoozed::class)->due($db, 100);
    $db->statement('set role "'.$appRole.'"');
    $woken = 0;
    foreach ($due as $workspaceId => $ids) {
        $woken += app(WakeSnoozed::class)->wake($workspaceId, $ids);
    }

    return $woken;
}
beforeEach(function (): void {
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->inbox = inboxWithConversation();
    $this->ws = $this->inbox['workspace'];
    $this->c = $this->inbox['conversation'];
    $this->agent = teammate($this->ws, WorkspaceRole::Agent);
    $this->supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
});

it('keeps a tag catalogue that supervisors manage', function (): void {
    $vip = inboxAs($this->supervisor['headers'])->postJson('/v1/inbox/tags', ['name' => 'VIP', 'color' => 'purple'])->assertCreated()->json('data.id');
    inboxAs($this->supervisor['headers'])->postJson('/v1/inbox/tags', ['name' => 'vip', 'color' => 'red'])->assertConflict()->assertJsonPath('code', 'tag-exists');
    inboxAs($this->supervisor['headers'])->postJson('/v1/inbox/tags', ['name' => 'Lime', 'color' => 'lime'])->assertUnprocessable();
    inboxAs($this->agent['headers'])->postJson('/v1/inbox/tags', ['name' => 'x', 'color' => 'red'])->assertForbidden();
    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/tags/{$vip}", ['color' => 'red'])->assertForbidden();

    inboxAs($this->supervisor['headers'])->patchJson("/v1/inbox/tags/{$vip}", ['name' => 'عميل مهم', 'color' => 'amber'])->assertOk()->assertJsonPath('data.name', 'عميل مهم');
    expect(inboxAs($this->agent['headers'])->getJson('/v1/inbox/tags')->assertOk()->json('data.0'))->toMatchArray(['id' => $vip, 'color' => 'amber'])
        ->and(collect($this->realtime->sent)->where('data.type', 'tags.updated'))->toHaveCount(2)
        ->and(inboxAs($this->inbox['headers'])->getJson('/v1/workspace/audit')->json('data.*.action'))->toContain('inbox.tag_created', 'inbox.tag_updated');
});

it('tags conversations, sets their priority and filters by both', function (): void {
    $vip = inboxAs($this->supervisor['headers'])->postJson('/v1/inbox/tags', ['name' => 'VIP', 'color' => 'purple'])->json('data.id');
    $late = inboxAs($this->supervisor['headers'])->postJson('/v1/inbox/tags', ['name' => 'Late', 'color' => 'red'])->json('data.id');
    deliver($this->inbox['number'], customerWrites(from: '201099999999', id: 'wamid.other', pnid: $this->inbox['number']->external_id));

    $c = inboxAs($this->agent['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['tag_ids' => [$vip, $late], 'priority' => 'urgent'])->assertOk()->json('data');
    expect($c['priority'])->toBe('urgent')
        ->and(array_column($c['tags'], 'name'))->toBe(['Late', 'VIP']);
    $event = collect($this->realtime->sent)->where('data.type', 'conversation.updated')->last();
    expect($event['data'])->toMatchArray(['id' => $this->c, 'priority' => 'urgent']);

    expect(inboxAs($this->agent['headers'])->getJson("/v1/inbox/conversations?tag={$vip}")->json('data.*.id'))->toBe([$this->c])
        ->and(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations?priority=high,urgent')->json('data.*.id'))->toBe([$this->c])
        ->and(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations?priority=none')->json('data'))->toHaveCount(1);
    inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations?priority=critical')->assertUnprocessable();
    inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations?tag=x')->assertUnprocessable();

    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['tag_ids' => [$late]])->assertOk()->assertJsonCount(1, 'data.tags');
    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['priority' => 'critical'])->assertUnprocessable();

    // deleting a tag takes it off every conversation
    inboxAs($this->supervisor['headers'])->deleteJson("/v1/inbox/tags/{$late}")->assertNoContent();
    expect(inboxAs($this->agent['headers'])->getJson("/v1/inbox/conversations/{$this->c}")->json('data.tags'))->toBe([]);
    inboxAs(teammate($this->ws, WorkspaceRole::ReadOnly)['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['priority' => 'low'])->assertForbidden();
});

it("never applies another workspace's tags", function (): void {
    $other = inboxWithConversation('Other Store', '201099999999');
    $theirs = inboxAs($other['headers'])->postJson('/v1/inbox/tags', ['name' => 'Theirs', 'color' => 'blue'])->json('data.id');

    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['tag_ids' => [$theirs]])->assertUnprocessable()->assertJsonPath('code', 'unknown-tag');
    inboxAs($this->inbox['headers'])->patchJson("/v1/inbox/tags/{$theirs}", ['name' => 'Mine'])->assertNotFound();
    inboxAs($this->inbox['headers'])->deleteJson("/v1/inbox/tags/{$theirs}")->assertNotFound();
    expect(inboxAs($this->inbox['headers'])->getJson('/v1/inbox/tags')->json('data'))->toBe([]);
    inboxAs($other['headers'])->postJson("/v1/inbox/conversations/{$this->c}/snooze", ['preset' => 'tomorrow'])->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['priority' => 'urgent'])->assertNotFound();
});

it('snoozes until 9 tomorrow in the workspace time zone, and hides the conversation until then', function (): void {
    app(WorkspaceLocale::class)->update($this->ws, ['timezone' => 'Asia/Riyadh'], null);
    $this->travelTo(new DateTimeImmutable('2026-12-14T22:30:00+00:00')); // 01:30 on the 15th in Riyadh

    $c = inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/snooze", ['preset' => 'tomorrow'])->assertOk()->json('data');
    expect($c['snoozed_until'])->toBe('2026-12-16T06:00:00+00:00') // 09:00 on the 16th in Riyadh (the 15th is today there)
        ->and($c['snoozed_by'])->toBe($this->agent['user']->id)
        ->and(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations')->json('data'))->toBe([])
        ->and(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations?snoozed=only')->json('data.*.id'))->toBe([$this->c])
        ->and(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations?snoozed=include')->json('data'))->toHaveCount(1);

    // a time without an offset is the workspace's local time
    inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/snooze", ['until' => '2026-12-15T18:00'])
        ->assertOk()->assertJsonPath('data.snoozed_until', '2026-12-15T15:00:00+00:00');
    inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/snooze", ['until' => '2026-12-15T18:00:00+02:00'])
        ->assertOk()->assertJsonPath('data.snoozed_until', '2026-12-15T16:00:00+00:00');

    // the tick wakes it when the time comes, and tells whoever snoozed it
    expect(wakeSnoozed($this->ws))->toBe(0);
    $this->travelTo(new DateTimeImmutable('2026-12-15T16:00:01+00:00'));
    $this->realtime->sent = [];
    expect(wakeSnoozed($this->ws))->toBe(1);
    expect(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations')->json('data.0.snoozed_until'))->toBeNull()
        ->and(collect($this->realtime->sent)->map(fn (array $m): string => $m['channel'].' '.$m['data']['type'])->all())
        ->toBe(["inbox:{$this->ws} conversation.updated", "user:{$this->agent['user']->id} conversation.snooze_ended"]);
});

it('wakes a snoozed conversation when the customer writes, and when someone wakes it', function (): void {
    inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/snooze", ['preset' => 'next_week'])->assertOk();
    deliver($this->inbox['number'], customerWrites(id: 'wamid.again', pnid: $this->inbox['number']->external_id));
    expect(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations')->json('data.0'))->toMatchArray(['id' => $this->c, 'snoozed_until' => null, 'snoozed_by' => null]);

    inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/snooze", ['preset' => 'next_week'])->assertOk();
    inboxAs($this->agent['headers'])->deleteJson("/v1/inbox/conversations/{$this->c}/snooze")->assertOk()->assertJsonPath('data.snoozed_until', null);
});

it('checks snooze times', function (array $body, int $status): void {
    inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/snooze", $body)->assertStatus($status);
})->with([
    'nothing' => [[], 422],
    'in the past' => [['until' => '2020-01-01T10:00:00Z'], 422],
    'too far' => [['until' => now()->addDays(91)->format(DATE_ATOM)], 422],
    'not a date' => [['until' => 'tomorrow-ish'], 422],
    'a date that does not exist' => [['until' => '2026-02-31T10:00'], 422],
    'an unknown preset' => [['preset' => 'someday'], 422],
    'in an hour' => [['until' => now()->addHour()->format(DATE_ATOM)], 200],
]);

it('runs the wake-up tick on every shard', function (): void {
    $this->artisan('inbox:wake-snoozed')->assertSuccessful()->expectsOutputToContain('Woke');
});

it("doesn't snooze closed conversations, and closing ends a snooze", function (): void {
    inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/snooze", ['preset' => 'tomorrow'])->assertOk();
    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/conversations/{$this->c}", ['status' => 'closed'])->assertOk()->assertJsonPath('data.snoozed_until', null);
    inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/snooze", ['preset' => 'tomorrow'])->assertConflict()->assertJsonPath('code', 'conversation-closed');
});
