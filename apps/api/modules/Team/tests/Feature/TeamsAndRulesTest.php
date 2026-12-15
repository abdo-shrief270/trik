<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\Workspaces\Domain\WorkspaceRole;

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
});

it('shows the default rules: always open, nothing automatic', function (): void {
    inboxAs($this->owner['headers'])->getJson('/v1/team/rules')->assertOk()
        ->assertJsonPath('data.timezone', 'Africa/Cairo')
        ->assertJsonPath('data.open_now', true)
        ->assertJsonPath('data.hours.enabled', false)
        ->assertJsonPath('data.hours.days.fri', [])
        ->assertJsonPath('data.assignment.strategy', 'off')
        ->assertJsonPath('data.auto_away_minutes', 10)
        ->assertJsonPath('data.messages.welcome', ['enabled' => false, 'text' => ['ar' => null, 'en' => null]])
        ->assertJsonPath('data.messages.cooldown_hours', 12)
        ->assertJsonPath('data.response_targets', ['first_response_minutes' => null, 'next_response_minutes' => null, 'business_hours' => true]);
});

it('saves working hours, closures, messages and targets, and audits the change', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-18 10:00', new DateTimeZone('Africa/Cairo'))); // a Friday
    $day = [['from' => '09:00', 'to' => '17:00']];

    inboxAs($this->owner['headers'])->patchJson('/v1/team/rules', [
        'hours' => ['enabled' => true, 'days' => ['sun' => $day, 'mon' => $day, 'thu' => $day], 'closures' => [['from' => '2026-12-25', 'name' => 'عيد']]],
        'assignment' => ['strategy' => 'least_busy', 'reassign_offline' => true],
        'messages' => ['away' => ['enabled' => true, 'text' => ['ar' => 'إحنا برّه مواعيد العمل', 'en' => '  ']], 'cooldown_hours' => 6],
        'response_targets' => ['first_response_minutes' => 15, 'next_response_minutes' => 60],
    ])->assertOk()
        ->assertJsonPath('data.open_now', false)
        ->assertJsonPath('data.hours.days.sun', $day)
        ->assertJsonPath('data.hours.closures', [['from' => '2026-12-25', 'to' => '2026-12-25', 'name' => 'عيد']])
        ->assertJsonPath('data.assignment', ['strategy' => 'least_busy', 'reassign_offline' => true, 'reassign_manual' => false, 'default_capacity' => null])
        ->assertJsonPath('data.messages.away', ['enabled' => true, 'text' => ['ar' => 'إحنا برّه مواعيد العمل', 'en' => null]])
        ->assertJsonPath('data.messages.cooldown_hours', 6)
        ->assertJsonPath('data.response_targets.first_response_minutes', 15);

    // a partial change keeps the rest
    inboxAs($this->owner['headers'])->patchJson('/v1/team/rules', ['auto_away_minutes' => null])->assertOk()
        ->assertJsonPath('data.auto_away_minutes', null)
        ->assertJsonPath('data.assignment.strategy', 'least_busy');

    $audit = inWs($this->ws, fn () => DB::connection('pgsql')->table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'team.settings_changed')->orderBy('created_at')->orderBy('id')->get());
    expect($audit)->toHaveCount(2)
        ->and(json_decode((string) $audit[0]->data, true)['changed'])->toContain('hours', 'assignment', 'messages', 'response_targets');
});

it('refuses rules that cannot work', function (array $body, string $field): void {
    inboxAs($this->owner['headers'])->patchJson('/v1/team/rules', $body)->assertUnprocessable()->assertJsonPath('code', 'validation-failed')
        ->assertJsonStructure(['errors' => [$field]]);
})->with([
    'hours on without ranges' => [['hours' => ['enabled' => true]], 'hours.days'],
    'overlapping ranges' => [['hours' => ['days' => ['mon' => [['from' => '09:00', 'to' => '12:00'], ['from' => '11:00', 'to' => '13:00']]]]], 'hours'],
    'a closure backwards' => [['hours' => ['closures' => [['from' => '2026-12-26', 'to' => '2026-12-25']]]], 'hours'],
    'welcome without text' => [['messages' => ['welcome' => ['enabled' => true]]], 'messages.welcome.text'],
    'a text too long' => [['messages' => ['away' => ['text' => ['ar' => str_repeat('x', 1001)]]]], 'messages.away.text.ar'],
    'an unknown strategy' => [['assignment' => ['strategy' => 'random']], 'assignment.strategy'],
    'a target of zero' => [['response_targets' => ['first_response_minutes' => 0]], 'response_targets.first_response_minutes'],
    'an unknown field' => [['messages' => ['goodbye' => []]], 'messages'],
]);

it('manages teams: members on the workspace only, unique names, audited', function (): void {
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $outsider = ownerWithWorkspace('Other');

    $team = inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => ' Sales ', 'member_ids' => [$agent['user']->id, $this->owner['user']->id], 'assignment_strategy' => 'round_robin'])
        ->assertCreated()->assertJsonPath('data.name', 'Sales')->assertJsonPath('data.assignment_strategy', 'round_robin')->json('data');
    expect($team['member_ids'])->toEqualCanonicalizing([$agent['user']->id, $this->owner['user']->id]);

    inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => 'sales'])->assertUnprocessable()->assertJsonStructure(['errors' => ['name']]);
    inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => 'Support', 'member_ids' => [$outsider['user']->id]])->assertUnprocessable()->assertJsonStructure(['errors' => ['member_ids']]);

    inboxAs($this->owner['headers'])->patchJson("/v1/team/teams/{$team['id']}", ['member_ids' => [$agent['user']->id], 'assignment_strategy' => null])->assertOk()
        ->assertJsonPath('data.member_ids', [$agent['user']->id])->assertJsonPath('data.assignment_strategy', null)->assertJsonPath('data.name', 'Sales');
    inboxAs($this->owner['headers'])->getJson('/v1/team/teams')->assertOk()->assertJsonCount(1, 'data');

    // another workspace sees nothing and changes nothing
    inboxAs($outsider['headers'])->getJson('/v1/team/teams')->assertOk()->assertJsonCount(0, 'data');
    inboxAs($outsider['headers'])->patchJson("/v1/team/teams/{$team['id']}", ['name' => 'Mine'])->assertNotFound();
    inboxAs($outsider['headers'])->deleteJson("/v1/team/teams/{$team['id']}")->assertNotFound();

    expect(inWs($this->ws, fn () => DB::connection('pgsql')->table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'like', 'team.%')->orderBy('created_at')->orderBy('id')->pluck('action')->all()))->toBe(['team.created', 'team.updated']);
});

it('puts conversations in a team queue, filters by team, and keeps them when the team goes', function (): void {
    $sales = inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => 'Sales'])->json('data.id');
    $other = ownerWithWorkspace('Other');
    $foreign = inboxAs($other['headers'])->postJson('/v1/team/teams', ['name' => 'Theirs'])->json('data.id');
    deliver($this->number, customerWrites(id: 'wamid.T1'));
    deliver($this->number, customerWrites(from: '201099999999', id: 'wamid.T2'));
    $ids = array_column(inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->json('data'), 'id');

    inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$ids[0]}", ['team_id' => $sales])->assertOk()->assertJsonPath('data.team_id', $sales);
    inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$ids[1]}", ['team_id' => $foreign])->assertUnprocessable()->assertJsonStructure(['errors' => ['team_id']]);

    expect(array_column(inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations?team={$sales}")->json('data'), 'id'))->toBe([$ids[0]])
        ->and(array_column(inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations?team=none')->json('data'), 'id'))->toBe([$ids[1]]);
    inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations?team=sales')->assertUnprocessable();

    // the timeline shows who moved it
    inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$ids[0]}/assignments")->assertOk()
        ->assertJsonPath('data.0.team_id', $sales)->assertJsonPath('data.0.source', 'person')->assertJsonPath('data.0.actor_id', $this->owner['user']->id);
    inboxAs($other['headers'])->getJson("/v1/inbox/conversations/{$ids[0]}/assignments")->assertNotFound();

    inboxAs($this->owner['headers'])->deleteJson("/v1/team/teams/{$sales}")->assertNoContent();
    expect(inWs($this->ws, fn () => Conversation::query()->find($ids[0])->team_id))->toBeNull();
});

it('lets an agent move only their own or unassigned conversations to a team', function (): void {
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $sales = inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => 'Sales'])->json('data.id');
    deliver($this->number, customerWrites(id: 'wamid.M1'));
    $id = inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');
    inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$id}", ['assignee_id' => $this->owner['user']->id])->assertOk()
        ->assertJsonPath('data.assignment_source', 'person');

    inboxAs($agent['headers'])->patchJson("/v1/inbox/conversations/{$id}", ['team_id' => $sales])->assertForbidden()->assertJsonPath('code', 'cannot-assign');
    inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$id}", ['assignee_id' => null])->assertOk()->assertJsonPath('data.assignment_source', null);
    inboxAs($agent['headers'])->patchJson("/v1/inbox/conversations/{$id}", ['team_id' => $sales])->assertOk();
});

it('keeps teams to owners and admins; supervisors, agents, confirmation agents and read-only only look', function (): void {
    $supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
    inboxAs($supervisor['headers'])->getJson('/v1/team/teams')->assertOk();
    inboxAs($supervisor['headers'])->getJson('/v1/team/rules')->assertOk();
    inboxAs($supervisor['headers'])->postJson('/v1/team/teams', ['name' => 'X'])->assertForbidden();
    inboxAs($supervisor['headers'])->patchJson('/v1/team/rules', ['auto_away_minutes' => 5])->assertForbidden();
    foreach ([WorkspaceRole::Agent, WorkspaceRole::ConfirmationAgent] as $role) {
        $member = teammate($this->ws, $role); // #553: who to move a conversation to
        inboxAs($member['headers'])->getJson('/v1/team/teams')->assertOk();
        inboxAs($member['headers'])->getJson('/v1/team/rules')->assertOk();
        inboxAs($member['headers'])->postJson('/v1/team/teams', ['name' => 'X'])->assertForbidden();
        inboxAs($member['headers'])->patchJson('/v1/team/rules', ['assignment' => ['default_capacity' => 3]])->assertForbidden();
    }
    inboxAs(teammate($this->ws, WorkspaceRole::Marketer)['headers'])->getJson('/v1/team/rules')->assertForbidden();
    // a default capacity for agents without their own: 1–1000 or null
    inboxAs($this->owner['headers'])->patchJson('/v1/team/rules', ['assignment' => ['default_capacity' => 0]])->assertUnprocessable();
    inboxAs($this->owner['headers'])->patchJson('/v1/team/rules', ['assignment' => ['default_capacity' => '5x']])->assertUnprocessable();
    inboxAs($this->owner['headers'])->patchJson('/v1/team/rules', ['assignment' => ['default_capacity' => 4]])->assertOk()->assertJsonPath('data.assignment.default_capacity', 4);
    inboxAs($this->owner['headers'])->patchJson('/v1/team/rules', ['assignment' => ['default_capacity' => null]])->assertOk()->assertJsonPath('data.assignment.default_capacity', null);
    app(TenantContext::class)->forget();
});
