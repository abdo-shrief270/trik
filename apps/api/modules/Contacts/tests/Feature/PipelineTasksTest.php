<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Contacts\Application\Jobs\SendTaskReminders;
use Modules\Contacts\Application\TaskReminders;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Domain\WorkspaceRole;

/** The sales pipeline and lost reasons (#270, #271), tasks and follow-ups with reminders (#272). */
beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    $this->rt = new RecordingRealtime;
    app()->instance(Realtime::class, $this->rt);
    $this->inbox = inboxWithConversation();
    $this->ws = $this->inbox['workspace'];
    $this->h = $this->inbox['headers'];
    $this->contact = (string) inWs($this->ws, fn () => DB::table('contacts_contacts')->value('id'));
});

function crmPost(array $headers, string $url, array $body): TestResponse
{
    return inboxAs($headers)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson($url, $body);
}

it('starts with default stages and reasons, moves deals and reports won and lost by reason', function (): void {
    $p = inboxAs($this->h)->getJson('/v1/crm/pipeline')->assertOk()->json('data');
    expect(array_column($p['stages'], 'key'))->toBe(['new_lead', 'contacted', 'interested', 'customer', 'repeat_customer', 'lost'])
        ->and($p['lost_reasons'])->toHaveCount(5);
    $lost = collect($p['stages'])->firstWhere('kind', 'lost')['id'];
    $won = collect($p['stages'])->firstWhere('kind', 'won')['id'];

    $deal = crmPost($this->h, '/v1/crm/deals', ['contact_id' => $this->contact, 'title' => 'Wedding dress', 'value' => 250_000, 'conversation_id' => $this->inbox['conversation']])
        ->assertCreated()->json('data');
    expect($deal['stage_id'])->toBe($p['stages'][0]['id'])->and($deal['contact']['id'])->toBe($this->contact)->and($deal['status'])->toBe('open');

    inboxAs($this->h)->postJson("/v1/crm/deals/{$deal['id']}/move", ['stage_id' => $lost])->assertUnprocessable()->assertJsonPath('code', 'lost-reason-required');
    inboxAs($this->h)->postJson("/v1/crm/deals/{$deal['id']}/move", ['stage_id' => $lost, 'lost_reason_id' => $p['lost_reasons'][0]['id'], 'lost_note' => 'too much'])
        ->assertOk()->assertJsonPath('data.status', 'lost');
    $second = crmPost($this->h, '/v1/crm/deals', ['contact_id' => $this->contact, 'title' => 'Abaya', 'value' => 90_000])->assertCreated()->json('data.id');
    inboxAs($this->h)->postJson("/v1/crm/deals/{$second}/move", ['stage_id' => $won])->assertOk()->assertJsonPath('data.status', 'won');

    $r = inboxAs($this->h)->getJson('/v1/crm/pipeline/report')->assertOk()->json('data');
    expect($r['won']['count'])->toBe(1)->and($r['won']['value'])->toBe(90_000)
        ->and($r['lost']['count'])->toBe(1)->and($r['win_rate'])->toEqual(0.5)
        ->and($r['lost_by_reason'][0]['reason_id'])->toBe($p['lost_reasons'][0]['id']);

    $timeline = inboxAs($this->h)->getJson("/v1/contacts/{$this->contact}/timeline")->assertOk()->json('data');
    expect(array_column($timeline, 'type'))->toContain('contact_deal_created', 'contact_deal_lost', 'contact_deal_won');

    inboxAs($this->h)->getJson('/v1/crm/deals?status=lost')->assertOk()->assertJsonCount(1, 'data');
    inboxAs($this->h)->getJson("/v1/crm/deals?contact_id={$this->contact}")->assertOk()->assertJsonCount(2, 'data');
});

it('answers a new deal with its currency: the shop\'s own', function (): void {
    crmPost($this->h, '/v1/crm/deals', ['contact_id' => $this->contact, 'title' => 'Uniforms', 'value' => 1_250_050])
        ->assertCreated()->assertJsonPath('data.currency', 'EGP');

    app(WorkspaceLocale::class)->update($this->ws, ['currency' => 'KWD'], null);
    $id = crmPost($this->h, '/v1/crm/deals', ['contact_id' => $this->contact, 'title' => 'Uniforms', 'value' => 1250])
        ->assertCreated()->assertJsonPath('data.currency', 'KWD')->json('data.id');
    inboxAs($this->h)->getJson("/v1/crm/deals/{$id}")->assertOk()->assertJsonPath('data.currency', 'KWD');
});

it('customises stages, refuses removing a stage that holds deals and archives dropped reasons', function (): void {
    $p = inboxAs($this->h)->getJson('/v1/crm/pipeline')->assertOk()->json('data');
    crmPost($this->h, '/v1/crm/deals', ['contact_id' => $this->contact, 'title' => 'X'])->assertCreated();

    inboxAs($this->h)->putJson('/v1/crm/pipeline/stages', ['stages' => [['name' => 'Only won', 'kind' => 'won']]])->assertUnprocessable();
    inboxAs($this->h)->putJson('/v1/crm/pipeline/stages', ['stages' => [['name' => 'Fresh', 'kind' => 'open'], ['name' => 'Done', 'kind' => 'won']]])
        ->assertConflict()->assertJsonPath('code', 'stage-has-deals');
    $stages = [['id' => $p['stages'][0]['id'], 'name' => 'New', 'kind' => 'open'], ['name' => 'Quoted', 'kind' => 'open'], ['name' => 'Paid', 'kind' => 'won'], ['name' => 'Gone', 'kind' => 'lost']];
    $after = inboxAs($this->h)->putJson('/v1/crm/pipeline/stages', ['stages' => $stages])->assertOk()->json('data');
    expect(array_column($after['stages'], 'name'))->toBe(['New', 'Quoted', 'Paid', 'Gone'])->and($after['stages'][0]['deals'])->toBe(1);

    $after = inboxAs($this->h)->putJson('/v1/crm/pipeline/lost-reasons', ['reasons' => [['id' => $p['lost_reasons'][1]['id'], 'label' => 'Silent'], ['label' => 'Fake order']]])->assertOk()->json('data');
    expect(array_column($after['lost_reasons'], 'label'))->toBe(['Silent', 'Fake order']);
});

it('keeps deals to their workspace and their links to the same customer', function (): void {
    $other = inboxWithConversation('Other', '201099999999');
    $otherContact = (string) inWs($other['workspace'], fn () => DB::table('contacts_contacts')->value('id'));
    crmPost($this->h, '/v1/crm/deals', ['contact_id' => $otherContact, 'title' => 'X'])->assertUnprocessable();
    crmPost($this->h, '/v1/crm/deals', ['contact_id' => $this->contact, 'title' => 'X', 'conversation_id' => $other['conversation']])->assertUnprocessable();
    $deal = crmPost($this->h, '/v1/crm/deals', ['contact_id' => $this->contact, 'title' => 'X'])->assertCreated()->json('data.id');
    inboxAs($other['headers'])->getJson("/v1/crm/deals/{$deal}")->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/crm/deals/{$deal}", ['title' => 'mine'])->assertNotFound();
    inboxAs($this->h)->patchJson("/v1/crm/deals/{$deal}", ['owner_id' => $other['user']->id])->assertUnprocessable();

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson('/v1/crm/pipeline')->assertOk();
    inboxAs($agent['headers'])->putJson('/v1/crm/pipeline/stages', ['stages' => [['name' => 'A', 'kind' => 'open']]])->assertForbidden();
    $viewer = teammate($this->ws, WorkspaceRole::ReadOnly);
    crmPost($viewer['headers'], '/v1/crm/deals', ['contact_id' => $this->contact, 'title' => 'X'])->assertForbidden();
});

it('lists open tasks overdue first, lets owners finish them and reminds the owner once', function (): void {
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $late = crmPost($this->h, '/v1/crm/tasks', ['title' => 'Call back', 'due_at' => now()->subHour()->toIso8601String(), 'conversation_id' => $this->inbox['conversation']])
        ->assertCreated()->json('data');
    expect($late['contact']['id'])->toBe($this->contact)->and($late['overdue'])->toBeTrue()->and($late['owner_id'])->toBe($this->inbox['user']->id);
    $soon = crmPost($this->h, '/v1/crm/tasks', ['title' => 'Send catalogue', 'due_at' => now()->addDay()->toIso8601String(), 'owner_id' => $agent['user']->id])
        ->assertCreated()->json('data');

    expect(array_column(inboxAs($this->h)->getJson('/v1/crm/tasks')->assertOk()->json('data'), 'id'))->toBe([$late['id'], $soon['id']]);
    inboxAs($this->h)->getJson('/v1/crm/tasks?overdue=1')->assertOk()->assertJsonCount(1, 'data');
    inboxAs($agent['headers'])->getJson('/v1/crm/tasks?owner=me')->assertOk()->assertJsonCount(1, 'data');

    // an agent can't give tasks away or change someone else's
    crmPost($agent['headers'], '/v1/crm/tasks', ['title' => 'X', 'due_at' => now()->addHour()->toIso8601String(), 'owner_id' => $this->inbox['user']->id])->assertForbidden();
    inboxAs($agent['headers'])->patchJson("/v1/crm/tasks/{$late['id']}", ['status' => 'done'])->assertForbidden();
    inboxAs($agent['headers'])->patchJson("/v1/crm/tasks/{$soon['id']}", ['status' => 'done'])->assertOk()->assertJsonPath('data.status', 'done');
    inboxAs($this->h)->getJson('/v1/crm/tasks?status=done')->assertOk()->assertJsonCount(1, 'data');

    // reminders: the tick queues the overdue one, the job pushes it to the owner once
    Queue::fake([SendOutgoingMessage::class, SendTaskReminders::class]);
    // what contacts:tick does on each shard (its owner connection can't see the test's rows: read as the owner here)
    $db = shardOf($this->ws);
    $db->statement('set role "'.$db->scalar('select session_user').'"');
    $due = app(TaskReminders::class)->due($db, 100);
    $db->statement('set role "'.config('database.connections.pgsql.role').'"');
    expect($due)->toBe([$this->ws => [$late['id']]]);
    app(TaskReminders::class)->queue($this->ws, $due[$this->ws]);
    $this->artisan('contacts:tick')->assertSuccessful();
    Queue::assertPushed(SendTaskReminders::class, fn (SendTaskReminders $j) => $j->taskIds === [$late['id']]);
    inWs($this->ws, fn () => app(TaskReminders::class)->send([$late['id']]));
    inWs($this->ws, fn () => app(TaskReminders::class)->send([$late['id']]));
    $pushed = array_values(array_filter($this->rt->sent, fn (array $m) => ($m['data']['type'] ?? null) === 'task.reminder'));
    expect($pushed)->toHaveCount(1)->and($pushed[0]['channel'])->toBe('user:'.$this->inbox['user']->id);

    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson("/v1/crm/tasks/{$late['id']}")->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/crm/tasks/{$late['id']}", ['status' => 'done'])->assertNotFound();
});

it('sends no reminder to an owner who left the team', function (): void {
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $task = crmPost($this->h, '/v1/crm/tasks', ['title' => 'Call back', 'due_at' => now()->subHour()->toIso8601String(), 'owner_id' => $agent['user']->id, 'contact_id' => $this->contact])
        ->assertCreated()->json('data');
    inboxAs($this->h)->deleteJson("/v1/workspace/members/{$agent['user']->id}")->assertNoContent();

    expect(inWs($this->ws, fn () => app(TaskReminders::class)->send([$task['id']])))->toBe(0);
    expect(array_filter($this->rt->sent, fn (array $m) => ($m['data']['type'] ?? null) === 'task.reminder'))->toBeEmpty();
    // claimed all the same: the next tick doesn't pick it up again
    expect(inWs($this->ws, fn () => DB::table('contacts_tasks')->where('id', $task['id'])->value('reminded_at')))->not->toBeNull();
});
