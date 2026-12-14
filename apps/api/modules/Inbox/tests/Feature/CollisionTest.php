<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

/** Collision detection (#63): who is viewing or typing, and the reply guard. */
function replyAs(array $headers, string $conversation, array $body): TestResponse
{
    test()->travel(1)->seconds(); // messages in order, whatever the clock's resolution

    return inboxAs([...$headers, 'Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/inbox/conversations/{$conversation}/messages", ['type' => 'text', ...$body]);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->inbox = inboxWithConversation('Presence '.Str::random(6));
    $this->ws = $this->inbox['workspace'];
    $this->c = $this->inbox['conversation'];
    $this->a = teammate($this->ws, WorkspaceRole::Agent);
    $this->b = teammate($this->ws, WorkspaceRole::Agent);
});

it('shows who is viewing and typing, and forgets them after 20 seconds', function (): void {
    $url = "/v1/inbox/conversations/{$this->c}/presence";
    inboxAs($this->a['headers'])->postJson($url, ['state' => 'viewing'])->assertOk()->assertJsonCount(1, 'data');
    $list = inboxAs($this->b['headers'])->postJson($url, ['state' => 'typing'])->assertOk()->json('data');

    expect(collect($list)->pluck('state', 'user_id')->all())->toEqual([$this->a['user']->id => 'viewing', $this->b['user']->id => 'typing']);
    $updates = collect($this->realtime->sent)->where('data.type', 'presence.updated');
    expect($updates)->toHaveCount(2)
        ->and($updates->last()['channel'])->toBe("inbox:{$this->ws}")
        ->and($updates->last()['data']['conversation_id'])->toBe($this->c);

    // a heartbeat that changes nothing tells nobody
    inboxAs($this->a['headers'])->postJson($url, ['state' => 'viewing'])->assertOk();
    expect(collect($this->realtime->sent)->where('data.type', 'presence.updated'))->toHaveCount(2);

    inboxAs($this->b['headers'])->postJson($url, ['state' => 'left'])->assertOk()->assertJsonCount(1, 'data');
    $this->travel(21)->seconds();
    expect(inboxAs($this->a['headers'])->getJson($url)->assertOk()->json('data'))->toBe([]);

    inboxAs($this->a['headers'])->postJson($url, ['state' => 'dancing'])->assertUnprocessable();
});

it('keeps presence inside the workspace', function (): void {
    $other = ownerWithWorkspace('Elsewhere');
    inboxAs($other['headers'])->postJson("/v1/inbox/conversations/{$this->c}/presence", ['state' => 'viewing'])->assertNotFound();
    inboxAs($other['headers'])->getJson("/v1/inbox/conversations/{$this->c}/presence")->assertNotFound();
    inboxAs(teammate($this->ws, WorkspaceRole::Marketer)['headers'])->getJson("/v1/inbox/conversations/{$this->c}/presence")->assertForbidden();
});

it('limits heartbeats', function (): void {
    for ($i = 0; $i < 120; $i++) {
        inboxAs($this->a['headers'])->postJson("/v1/inbox/conversations/{$this->c}/presence", ['state' => 'viewing'])->assertOk();
    }
    inboxAs($this->a['headers'])->postJson("/v1/inbox/conversations/{$this->c}/presence", ['state' => 'viewing'])->assertStatus(429);
});

it('stops a reply when someone else answered after the last message the agent saw', function (): void {
    $seen = inboxAs($this->a['headers'])->getJson("/v1/inbox/conversations/{$this->c}/messages")->json('data.0.id');
    $this->travel(1)->seconds();
    $bReply = replyAs($this->b['headers'], $this->c, ['text' => 'أنا هرد'])->assertStatus(202)->json('data.id');
    $this->travel(1)->seconds();

    replyAs($this->a['headers'], $this->c, ['text' => 'وأنا كمان', 'last_seen_message_id' => $seen])
        ->assertStatus(409)->assertJsonPath('code', 'conversation-changed')->assertJsonPath('message.id', $bReply);
    // sending anyway, or after reading the new reply
    replyAs($this->a['headers'], $this->c, ['text' => 'وأنا كمان', 'last_seen_message_id' => $seen, 'force' => true])->assertStatus(202);
    $mine = replyAs($this->b['headers'], $this->c, ['text' => 'تاني', 'last_seen_message_id' => $bReply])->assertStatus(409); // A's forced reply
    expect($mine->json('message.sent_by'))->toBe($this->a['user']->id);

    $latest = inboxAs($this->a['headers'])->getJson("/v1/inbox/conversations/{$this->c}/messages")->json('data.0.id');
    // your own replies never stop you
    replyAs($this->a['headers'], $this->c, ['text' => 'تمام', 'last_seen_message_id' => $seen])->assertStatus(409); // B's is still newer
    replyAs($this->b['headers'], $this->c, ['text' => 'تمام', 'last_seen_message_id' => $latest])->assertStatus(202);
    replyAs($this->b['headers'], $this->c, ['text' => 'تمام تاني', 'last_seen_message_id' => $latest])->assertStatus(202);
    // without the field, replies go out as before
    replyAs($this->a['headers'], $this->c, ['text' => 'بدون'])->assertStatus(202);
});

it('refuses a last-seen message that is not part of the conversation', function (): void {
    $other = inboxWithConversation('Other Store', '201099999999');
    $foreign = inboxAs($other['headers'])->getJson("/v1/inbox/conversations/{$other['conversation']}/messages")->json('data.0.id');

    replyAs($this->a['headers'], $this->c, ['text' => 'x', 'last_seen_message_id' => $foreign])->assertUnprocessable()->assertJsonValidationErrors('last_seen_message_id');
    replyAs($this->a['headers'], $this->c, ['text' => 'x', 'last_seen_message_id' => (string) Str::uuid()])->assertUnprocessable();
    replyAs($this->a['headers'], $this->c, ['text' => 'x', 'last_seen_message_id' => 'nope'])->assertUnprocessable();
});
