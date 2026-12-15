<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

/** Internal notes and @mentions (#62). */
function writeNote(array $headers, string $conversation, array $body): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/inbox/conversations/{$conversation}/notes", $body);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->inbox = inboxWithConversation();
    $this->ws = $this->inbox['workspace'];
    $this->c = $this->inbox['conversation'];
    $this->agent = teammate($this->ws, WorkspaceRole::Agent);
    $this->supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
});

it('writes a note that never goes to WhatsApp, and tells the people it mentions', function (): void {
    $messagesBefore = inWs($this->ws, fn () => DB::table('whatsapp_messages')->count());

    $n = writeNote($this->agent['headers'], $this->c, ['body' => '@Sara العميلة عايزة تغير العنوان', 'mentions' => [$this->supervisor['user']->id]])
        ->assertCreated()
        ->assertJsonPath('data.author_id', $this->agent['user']->id)
        ->assertJsonPath('data.mentions', [$this->supervisor['user']->id])
        ->json('data');

    expect(inWs($this->ws, fn () => DB::table('whatsapp_messages')->count()))->toBe($messagesBefore);
    Queue::assertNothingPushed();

    $types = collect($this->realtime->sent)->map(fn (array $m): string => $m['channel'].' '.$m['data']['type'])->all();
    expect($types)->toContain("inbox:{$this->ws} note.created", "user:{$this->supervisor['user']->id} mention.created");

    // the supervisor's feed and count; the agent (the author) has none
    $feed = inboxAs($this->supervisor['headers'])->getJson('/v1/inbox/mentions')->assertOk()->json('data');
    expect($feed)->toHaveCount(1)
        ->and($feed[0])->toMatchArray(['note_id' => $n['id'], 'conversation_id' => $this->c, 'author_id' => $this->agent['user']->id, 'read_at' => null])
        ->and($feed[0]['excerpt'])->toContain('العنوان')
        // the customer, so the feed reads without a request per item (#548)
        ->and($feed[0]['contact_id'])->toBe(inWs($this->ws, fn () => (string) DB::table('inbox_conversations')->where('id', $this->c)->value('contact_id')))
        ->and($feed[0]['customer_name'])->toBe('Mona');
    $event = collect($this->realtime->sent)->firstWhere('data.type', 'mention.created')['data'];
    expect($event)->toMatchArray(['author_name' => $this->agent['user']->name, 'customer_name' => 'Mona']);
    inboxAs($this->supervisor['headers'])->getJson('/v1/inbox/mentions/unread-count')->assertJsonPath('data.unread', 1);
    inboxAs($this->agent['headers'])->getJson('/v1/inbox/mentions/unread-count')->assertJsonPath('data.unread', 0);
    expect(inboxAs($this->supervisor['headers'])->getJson('/v1/inbox/conversations?mentioned=1')->json('data.*.id'))->toBe([$this->c])
        ->and(inboxAs($this->agent['headers'])->getJson('/v1/inbox/conversations?mentioned=true')->json('data'))->toBe([]);

    inboxAs($this->supervisor['headers'])->postJson('/v1/inbox/mentions/read', ['ids' => [$feed[0]['id']]])->assertOk()->assertJsonPath('data.unread', 0);
    expect(inboxAs($this->supervisor['headers'])->getJson('/v1/inbox/mentions?unread=1')->json('data'))->toBe([]);

    // in the timeline, next to the messages
    $page = inboxAs($this->agent['headers'])->getJson("/v1/inbox/conversations/{$this->c}/messages")->assertOk();
    expect($page->json('notes.*.id'))->toBe([$n['id']])->and($page->json('data'))->toHaveCount(1);
});

it('lets only team members who see conversations be mentioned', function (): void {
    $stranger = ownerWithWorkspace('Elsewhere');
    $blind = teammate($this->ws, WorkspaceRole::Marketer); // no inbox
    $reader = teammate($this->ws, WorkspaceRole::ReadOnly);

    writeNote($this->agent['headers'], $this->c, ['body' => 'x', 'mentions' => [$stranger['user']->id]])->assertUnprocessable()->assertJsonPath('code', 'mention-not-member');
    writeNote($this->agent['headers'], $this->c, ['body' => 'x', 'mentions' => [$blind['user']->id]])->assertUnprocessable()->assertJsonPath('code', 'mention-not-member');
    writeNote($this->agent['headers'], $this->c, ['body' => 'x', 'mentions' => ['not-a-uuid']])->assertUnprocessable();
    writeNote($this->agent['headers'], $this->c, ['body' => '   '])->assertUnprocessable();
    writeNote($this->agent['headers'], $this->c, ['body' => str_repeat('a', 4001)])->assertUnprocessable();
    // a read-only member may be mentioned (they can read the conversation); mentioning yourself is dropped
    writeNote($this->agent['headers'], $this->c, ['body' => 'x', 'mentions' => [$reader['user']->id, $this->agent['user']->id]])
        ->assertCreated()->assertJsonPath('data.mentions', [$reader['user']->id]);
});

it('lets agents and confirmation agents write notes, not read-only members', function (): void {
    writeNote(teammate($this->ws, WorkspaceRole::ReadOnly)['headers'], $this->c, ['body' => 'x'])->assertForbidden()->assertJsonPath('code', 'missing-permission');
    writeNote(teammate($this->ws, WorkspaceRole::ConfirmationAgent)['headers'], $this->c, ['body' => 'x'])->assertCreated();
    inboxAs(teammate($this->ws, WorkspaceRole::ReadOnly)['headers'])->getJson("/v1/inbox/conversations/{$this->c}/notes")->assertOk()->assertJsonCount(1, 'data');
});

it('lets the author edit and delete a note, audited, and updates mentions', function (): void {
    $reader = teammate($this->ws, WorkspaceRole::ReadOnly);
    $id = writeNote($this->agent['headers'], $this->c, ['body' => 'first', 'mentions' => [$this->supervisor['user']->id]])->json('data.id');

    inboxAs($this->supervisor['headers'])->patchJson("/v1/inbox/notes/{$id}", ['body' => 'hijack'])->assertForbidden()->assertJsonPath('code', 'not-note-author');
    inboxAs($this->supervisor['headers'])->deleteJson("/v1/inbox/notes/{$id}")->assertForbidden()->assertJsonPath('code', 'not-note-author');
    // the owner may delete anyone's note, never edit it
    inboxAs($this->inbox['headers'])->patchJson("/v1/inbox/notes/{$id}", ['body' => 'hijack'])->assertForbidden()->assertJsonPath('code', 'not-note-author');

    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/notes/{$id}", ['body' => 'second', 'mentions' => [$reader['user']->id]])
        ->assertOk()->assertJsonPath('data.body', 'second')->assertJsonPath('data.mentions', [$reader['user']->id])
        ->assertJsonPath('data.edited_at', fn ($v) => is_string($v));
    inboxAs($this->supervisor['headers'])->getJson('/v1/inbox/mentions/unread-count')->assertJsonPath('data.unread', 0);
    inboxAs($reader['headers'])->getJson('/v1/inbox/mentions/unread-count')->assertJsonPath('data.unread', 1);

    inboxAs($this->agent['headers'])->deleteJson("/v1/inbox/notes/{$id}")->assertNoContent();
    inboxAs($reader['headers'])->getJson('/v1/inbox/mentions/unread-count')->assertJsonPath('data.unread', 0);
    expect(inboxAs($this->agent['headers'])->getJson("/v1/inbox/conversations/{$this->c}/notes")->json('data'))->toBe([]);

    $actions = inboxAs($this->inbox['headers'])->getJson('/v1/workspace/audit')->assertOk()->json('data.*.action');
    expect($actions)->toContain('inbox.note_edited', 'inbox.note_deleted');
});

it('lets owners and admins delete anyone\'s note, audited with its author (decided 2026-12-14)', function (): void {
    $admin = teammate($this->ws, WorkspaceRole::Admin);
    $first = writeNote($this->agent['headers'], $this->c, ['body' => 'one', 'mentions' => [$this->supervisor['user']->id]])->json('data.id');
    $second = writeNote($this->supervisor['headers'], $this->c, ['body' => 'two'])->json('data.id');

    inboxAs($this->agent['headers'])->deleteJson("/v1/inbox/notes/{$second}")->assertForbidden()->assertJsonPath('code', 'not-note-author');
    inboxAs($admin['headers'])->patchJson("/v1/inbox/notes/{$first}", ['body' => 'x'])->assertForbidden()->assertJsonPath('code', 'not-note-author');
    inboxAs($admin['headers'])->deleteJson("/v1/inbox/notes/{$first}")->assertNoContent();
    inboxAs($this->inbox['headers'])->deleteJson("/v1/inbox/notes/{$second}")->assertNoContent();
    inboxAs($this->supervisor['headers'])->getJson('/v1/inbox/mentions/unread-count')->assertJsonPath('data.unread', 0);
    expect(inboxAs($this->agent['headers'])->getJson("/v1/inbox/conversations/{$this->c}/notes")->json('data'))->toBe([]);

    $deleted = collect(inboxAs($this->inbox['headers'])->getJson('/v1/workspace/audit')->assertOk()->json('data'))
        ->where('action', 'inbox.note_deleted')->values();
    expect($deleted)->toHaveCount(2)
        ->and($deleted->pluck('actor.id')->sort()->values()->all())->toBe(collect([$admin['user']->id, $this->inbox['user']->id])->sort()->values()->all())
        ->and($deleted->pluck('data.author_id')->sort()->values()->all())
        ->toBe(collect([$this->agent['user']->id, $this->supervisor['user']->id])->sort()->values()->all());
});

it('puts each note on the page of messages written around it', function (): void {
    $this->travel(1)->minutes();
    $early = writeNote($this->agent['headers'], $this->c, ['body' => 'after the first message'])->json('data.id');
    $this->travel(1)->minutes();
    deliver($this->inbox['number'], customerWrites(id: 'wamid.second', pnid: $this->inbox['number']->external_id));
    $this->travel(1)->minutes();
    $late = writeNote($this->agent['headers'], $this->c, ['body' => 'after the second message'])->json('data.id');

    $first = inboxAs($this->agent['headers'])->getJson("/v1/inbox/conversations/{$this->c}/messages?per_page=1")->assertOk();
    $second = inboxAs($this->agent['headers'])->getJson("/v1/inbox/conversations/{$this->c}/messages?per_page=1&cursor=".$first->json('meta.next_cursor'))->assertOk();

    expect($first->json('notes.*.id'))->toBe([$late])
        ->and($second->json('notes.*.id'))->toBe([$early]);
});

it('keeps notes and mentions inside their workspace', function (): void {
    $other = inboxWithConversation('Other Store', '201099999999');
    $id = writeNote($this->agent['headers'], $this->c, ['body' => 'secret', 'mentions' => [$this->supervisor['user']->id]])->json('data.id');

    inboxAs($other['headers'])->getJson("/v1/inbox/conversations/{$this->c}/notes")->assertNotFound();
    writeNote($other['headers'], $this->c, ['body' => 'x'])->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/inbox/notes/{$id}", ['body' => 'x'])->assertNotFound();
    inboxAs($other['headers'])->deleteJson("/v1/inbox/notes/{$id}")->assertNotFound();
    expect(inboxAs($other['headers'])->getJson('/v1/inbox/mentions')->json('data'))->toBe([]);
    // a member of the other workspace naming this one
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->getJson("/v1/inbox/conversations/{$this->c}/notes")->assertForbidden();
    // marking someone else's mentions read does nothing
    $mention = inboxAs($this->supervisor['headers'])->getJson('/v1/inbox/mentions')->json('data.0.id');
    inboxAs($this->agent['headers'])->postJson('/v1/inbox/mentions/read', ['ids' => [$mention]])->assertOk();
    inboxAs($this->supervisor['headers'])->getJson('/v1/inbox/mentions/unread-count')->assertJsonPath('data.unread', 1);
});
