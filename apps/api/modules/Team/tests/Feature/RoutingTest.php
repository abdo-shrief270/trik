<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Inbox\Application\Events\CustomerWrote;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Team\Application\AgentPresence;
use Modules\Team\Application\Assigner;
use Modules\Team\Application\AutoReplies;
use Modules\Team\Application\Branches;
use Modules\Team\Application\Jobs\RouteConversations;
use Modules\Team\Application\Jobs\SweepBacklog;
use Modules\Team\Application\ResponseTargets;
use Modules\Team\Domain\AgentStatus;
use Modules\Team\Infrastructure\Console\TickCommand;
use Modules\Team\Infrastructure\Models\Agent;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Domain\WorkspaceRole;

/** A customer message stamped with the app's clock (customerWrites() uses time(), which ignores travel). */
function routeWrites(WhatsAppNumber $number, string $from, string $id, string $text = 'السلام عليكم', string $pnid = 'PNID-1'): void
{
    deliver($number, CloudApi::wrap($pnid, [
        'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => $from]],
        'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]));
}

function routeConversation(string $ws, string $phone): Conversation
{
    return inWs($ws, fn (): Conversation => Conversation::query()->whereIn('contact_id', DB::table('contacts_contacts')->where('phone', $phone)->select('id'))->firstOrFail());
}

/** @return list<object> outbound messages to this phone */
function routeSent(string $ws, string $phone): array
{
    return inWs($ws, fn (): array => DB::table('whatsapp_messages')->where('direction', 'out')->where('contact_phone', $phone)->orderBy('created_at')->get()->all());
}

function routeRules(array $headers, array $rules): void
{
    inboxAs($headers)->patchJson('/v1/team/rules', $rules)->assertOk();
}

function routeOnline(array $member): void
{
    inboxAs($member['headers'])->putJson('/v1/team/agents/me/status', ['status' => 'online'])->assertOk()->assertJsonPath('data.status', 'online');
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]); // routing jobs run inline (sync queue)
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->travelTo(new DateTimeImmutable('2026-12-14 10:00', new DateTimeZone('Africa/Cairo'))); // a Monday morning
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    $this->a1 = teammate($this->ws, WorkspaceRole::Agent);
    $this->a2 = teammate($this->ws, WorkspaceRole::Agent);
});

afterEach(fn () => app(TenantContext::class)->forget());

describe('agent status and capacity (#86)', function (): void {
    it('sets one\'s own status, tells the inbox, and lists the team panel', function (): void {
        routeOnline($this->a1);
        inboxAs($this->a1['headers'])->putJson('/v1/team/agents/me/status', ['status' => 'busy'])->assertUnprocessable();
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['capacity' => 3, 'shift' => ['mon' => [['from' => '08:00', 'to' => '16:00']]]])->assertOk()
            ->assertJsonPath('data.capacity', 3)->assertJsonPath('data.on_shift', true)->assertJsonPath('data.shift.mon.0', ['from' => '08:00', 'to' => '16:00']);

        $event = collect($this->realtime->sent)->firstWhere('data.type', 'agent.status_changed');
        expect($event['channel'])->toBe("inbox:{$this->ws}")
            ->and($event['data'])->toMatchArray(['user_id' => $this->a1['user']->id, 'status' => 'online', 'source' => 'manual']);

        $panel = collect(inboxAs($this->a2['headers'])->getJson('/v1/team/agents')->assertOk()->json('data'))->keyBy('user_id');
        expect($panel->keys()->all())->toEqualCanonicalizing([$this->owner['user']->id, $this->a1['user']->id, $this->a2['user']->id])
            ->and($panel[$this->a1['user']->id])->toMatchArray(['status' => 'online', 'capacity' => 3, 'open_conversations' => 0, 'role' => 'agent', 'team_ids' => []])
            ->and($panel[$this->a2['user']->id]['status'])->toBe('offline'); // nobody is online until they say so
    });

    it('shows each member their own status, load, capacity and shift (#553)', function (): void {
        routeRules($this->owner['headers'], ['assignment' => ['default_capacity' => 4]]);
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['shift' => ['mon' => [['from' => '08:00', 'to' => '16:00']]]])->assertOk();
        routeOnline($this->a1);
        inboxAs($this->a1['headers'])->getJson('/v1/team/agents/me')->assertOk()
            ->assertJsonPath('data.user_id', $this->a1['user']->id)->assertJsonPath('data.status', 'online')->assertJsonPath('data.capacity', null)
            ->assertJsonPath('data.effective_capacity', 4)->assertJsonPath('data.open_conversations', 0)->assertJsonPath('data.on_shift', true)
            ->assertJsonPath('data.shift.mon.0', ['from' => '08:00', 'to' => '16:00']);
        // any member, also one who doesn't answer conversations; only ever themselves
        $marketer = teammate($this->ws, WorkspaceRole::Marketer);
        inboxAs($marketer['headers'])->getJson('/v1/team/agents/me')->assertOk()->assertJsonPath('data.user_id', $marketer['user']->id)
            ->assertJsonPath('data.status', 'offline')->assertJsonPath('data.role', 'marketer');
        $outsider = ownerWithWorkspace('Elsewhere');
        inboxAs([...$outsider['headers'], 'X-Workspace-Id' => $this->ws])->getJson('/v1/team/agents/me')->assertForbidden();
    });

    it('refuses bad changes, people from elsewhere and agents changing others', function (): void {
        $outsider = ownerWithWorkspace('Other');
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$outsider['user']->id}", ['capacity' => 2])->assertNotFound();
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['shift' => ['mon' => [['from' => '16:00', 'to' => '08:00']]]])->assertUnprocessable()->assertJsonStructure(['errors' => ['shift']]);
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['capacity' => 0])->assertUnprocessable();
        inboxAs($this->a2['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['status' => 'offline'])->assertForbidden();
        inboxAs($outsider['headers'])->getJson('/v1/team/agents')->assertOk()->assertJsonCount(1, 'data');
    });

    it('goes away when quiet, comes back with a heartbeat, and goes offline after an hour more', function (): void {
        routeOnline($this->a1);
        $presence = app(AgentPresence::class);

        $this->travel(9)->minutes();
        expect(inWs($this->ws, fn () => $presence->expire($this->a1['user']->id, AgentStatus::Away, 10)))->toBeFalse();
        $this->travel(2)->minutes();
        expect(inWs($this->ws, fn () => $presence->expire($this->a1['user']->id, AgentStatus::Away, 10)))->toBeTrue();
        inboxAs($this->a1['headers'])->postJson('/v1/team/agents/me/heartbeat')->assertOk()->assertJsonPath('data.status', 'online')->assertJsonPath('data.status_source', 'auto');

        $this->travel(11)->minutes();
        inWs($this->ws, fn () => $presence->expire($this->a1['user']->id, AgentStatus::Away, 10));
        $this->travel(30)->minutes();
        expect(inWs($this->ws, fn () => $presence->expire($this->a1['user']->id, AgentStatus::Offline, 70)))->toBeFalse();
        $this->travel(41)->minutes();
        expect(inWs($this->ws, fn () => $presence->expire($this->a1['user']->id, AgentStatus::Offline, 70)))->toBeTrue();
        // a heartbeat doesn't bring back someone offline: they say when they're back
        inboxAs($this->a1['headers'])->postJson('/v1/team/agents/me/heartbeat')->assertOk()->assertJsonPath('data.status', 'offline');

        // away by hand stays away
        inboxAs($this->a2['headers'])->putJson('/v1/team/agents/me/status', ['status' => 'away'])->assertOk();
        inboxAs($this->a2['headers'])->postJson('/v1/team/agents/me/heartbeat')->assertOk()->assertJsonPath('data.status', 'away');
        expect(collect($this->realtime->sent)->where('data.type', 'agent.status_changed')->pluck('data.status')->all())->toBe(['online', 'away', 'online', 'away', 'offline', 'away']);
    });
});

describe('smart assignment (#58)', function (): void {
    it('queues nothing on the webhook path until a rule acts, and sees a new rule at the next message', function (): void {
        Queue::fake([SendOutgoingMessage::class, RouteConversations::class]);
        deliver($this->number, customerWrites(from: '201011111111', id: 'wamid.Q1'));
        Queue::assertNotPushed(RouteConversations::class);

        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'round_robin']]);
        deliver($this->number, customerWrites(from: '201022222222', id: 'wamid.Q2'));
        Queue::assertPushed(RouteConversations::class, 1);

        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'off']]);
        $team = inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => 'Sales', 'assignment_strategy' => 'least_busy'])->assertCreated()->json('data.id');
        deliver($this->number, customerWrites(from: '201033333333', id: 'wamid.Q3'));
        Queue::assertPushed(RouteConversations::class, 2);

        inboxAs($this->owner['headers'])->deleteJson("/v1/team/teams/{$team}")->assertNoContent();
        deliver($this->number, customerWrites(from: '201044444444', id: 'wamid.Q4'));
        Queue::assertPushed(RouteConversations::class, 2);
    });

    it('takes turns among online agents, never someone away or offline, and records why', function (): void {
        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'round_robin']]);
        routeOnline($this->a1);
        routeOnline($this->a2);
        $away = teammate($this->ws, WorkspaceRole::Agent);
        inboxAs($away['headers'])->putJson('/v1/team/agents/me/status', ['status' => 'away'])->assertOk();

        foreach (range(1, 6) as $i) {
            routeWrites($this->number, "20100000000{$i}", "wamid.R{$i}");
        }
        $assigned = inWs($this->ws, fn () => Conversation::query()->pluck('assignee_id')->countBy()->all());
        expect($assigned)->toEqual([$this->a1['user']->id => 3, $this->a2['user']->id => 3]); // keys in any order

        $c = routeConversation($this->ws, '201000000001');
        expect($c->assignment_source)->toBe('auto');
        inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$c->id}/assignments")->assertOk()
            ->assertJsonPath('data.0.source', 'auto')->assertJsonPath('data.0.reason', 'new')->assertJsonPath('data.0.actor_id', null);
        inboxAs($this->owner['headers'])->getJson('/v1/team/agents')->assertOk();
    });

    it('gives the least busy agent the next conversation, within capacity and shift, else leaves it unassigned', function (): void {
        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'least_busy']]);
        routeOnline($this->a1);
        routeOnline($this->a2);
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a2['user']->id}", ['capacity' => 2])->assertOk();
        // a1 already has two (assigned by a person)
        foreach (['201000000011', '201000000012'] as $i => $phone) {
            routeWrites($this->number, $phone, "wamid.L{$i}");
        }
        foreach (['201000000011', '201000000012'] as $phone) {
            $id = routeConversation($this->ws, $phone)->id;
            inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$id}", ['assignee_id' => null])->assertOk();
            inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$id}", ['assignee_id' => $this->a1['user']->id])->assertOk();
        }

        routeWrites($this->number, '201000000013', 'wamid.L3');
        routeWrites($this->number, '201000000014', 'wamid.L4');
        expect(routeConversation($this->ws, '201000000013')->assignee_id)->toBe($this->a2['user']->id)
            ->and(routeConversation($this->ws, '201000000014')->assignee_id)->toBe($this->a2['user']->id);
        routeWrites($this->number, '201000000015', 'wamid.L5'); // a2 is full: a1 (2 open) is the least busy
        expect(routeConversation($this->ws, '201000000015')->assignee_id)->toBe($this->a1['user']->id);

        // a1's shift is over, a2 is full: nobody fits, the conversation waits unassigned
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['shift' => ['mon' => [['from' => '06:00', 'to' => '09:00']]]])->assertOk();
        routeWrites($this->number, '201000000016', 'wamid.L6');
        expect(routeConversation($this->ws, '201000000016')->assignee_id)->toBeNull();
    });

    it('assigns within a team\'s queue with the team\'s rule, and keeps a reopened conversation with its agent', function (): void {
        routeOnline($this->a1);
        routeOnline($this->a2);
        $team = inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => 'VIP', 'member_ids' => [$this->a2['user']->id], 'assignment_strategy' => 'round_robin'])->json('data.id');

        routeWrites($this->number, '201000000021', 'wamid.V1'); // the workspace's rule is off: unassigned
        $c = routeConversation($this->ws, '201000000021');
        expect($c->assignee_id)->toBeNull();

        inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$c->id}", ['team_id' => $team])->assertOk();
        expect(routeConversation($this->ws, '201000000021')->assignee_id)->toBe($this->a2['user']->id);

        inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$c->id}", ['status' => 'closed'])->assertOk();
        routeWrites($this->number, '201000000021', 'wamid.V2');
        expect(routeConversation($this->ws, '201000000021'))->status->value->toBe('open')->assignee_id->toBe($this->a2['user']->id);
        expect(collect(inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$c->id}/assignments")->json('data'))->pluck('reason')->all())->toBe(['team', null]);
    });

    it('sends an offline agent\'s conversations back through assignment, leaving a person\'s choice alone', function (): void {
        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'round_robin', 'reassign_offline' => true]]);
        routeOnline($this->a1);
        routeWrites($this->number, '201000000031', 'wamid.O1');
        routeWrites($this->number, '201000000032', 'wamid.O2');
        $manual = routeConversation($this->ws, '201000000032');
        inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$manual->id}", ['assignee_id' => null])->assertOk();
        inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$manual->id}", ['assignee_id' => $this->a1['user']->id])->assertOk();
        routeOnline($this->a2);

        inboxAs($this->a1['headers'])->putJson('/v1/team/agents/me/status', ['status' => 'offline'])->assertOk();

        expect(routeConversation($this->ws, '201000000031'))->assignee_id->toBe($this->a2['user']->id)->assignment_source->toBe('auto')
            ->and(routeConversation($this->ws, '201000000032'))->assignee_id->toBe($this->a1['user']->id)->assignment_source->toBe('person');
        $reasons = collect(inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations/'.routeConversation($this->ws, '201000000031')->id.'/assignments')->json('data'))->pluck('reason')->all();
        expect($reasons)->toBe(['agent_offline', 'agent_offline', 'new']);
    });

    it('never double-books: every assignment takes the workspace\'s lock and re-reads the conversation', function (): void {
        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'round_robin']]);
        routeOnline($this->a1);
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['capacity' => 1])->assertOk();
        routeWrites($this->number, '201000000041', 'wamid.C1');
        $c = routeConversation($this->ws, '201000000041');
        $wrote = new CustomerWrote($c->id, $c->contact_id, $this->number->id, (string) Str::uuid7(), 'hi', 'new');

        // the same batch routed again (a retry): nothing changes, nobody is over capacity
        inWs($this->ws, fn () => (new RouteConversations([$wrote]))->handle(app(ResponseTargets::class), app(Assigner::class), app(AutoReplies::class), app(Branches::class)));
        routeWrites($this->number, '201000000042', 'wamid.C2');
        expect(routeConversation($this->ws, '201000000042')->assignee_id)->toBeNull()
            ->and(inWs($this->ws, fn () => DB::table('team_assignment_events')->count()))->toBe(1);
    });
});

describe('welcome and away messages (#132)', function (): void {
    it('sends nothing by default', function (): void {
        routeWrites($this->number, '201000000051', 'wamid.N1');
        expect(routeSent($this->ws, '201000000051'))->toBe([]);
    });

    it('welcomes a new conversation in the customer\'s language, once, without marking it read', function (): void {
        routeRules($this->owner['headers'], ['messages' => ['welcome' => ['enabled' => true, 'text' => ['ar' => 'أهلاً بيك!', 'en' => 'Welcome!']]]]);

        routeWrites($this->number, '201000000061', 'wamid.W1', 'Hi, is this in stock?');
        $row = inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0');
        expect($row['unread_count'])->toBe(1)
            ->and($row['last_message'])->toMatchArray(['direction' => 'out', 'automatic' => true])
            ->and($row['response']['awaiting_since'])->not->toBeNull(); // an automatic message answers nothing
        routeWrites($this->number, '201000000061', 'wamid.W2', 'Hello?'); // the same open conversation
        $sent = routeSent($this->ws, '201000000061');
        expect($sent)->toHaveCount(1)
            ->and(json_decode((string) $sent[0]->body, true)['text']['body'])->toBe('Welcome!')
            ->and($sent[0]->sent_by)->toBeNull();

        expect(inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.unread_count'))->toBe(2);

        routeWrites($this->number, '201000000062', 'wamid.W3', 'السلام عليكم');
        expect(json_decode((string) routeSent($this->ws, '201000000062')[0]->body, true)['text']['body'])->toBe('أهلاً بيك!');
    });

    it('welcomes a reopened conversation again only after the cooldown', function (): void {
        routeRules($this->owner['headers'], ['messages' => ['welcome' => ['enabled' => true, 'text' => ['ar' => 'أهلاً']], 'cooldown_hours' => 12]]);
        routeWrites($this->number, '201000000071', 'wamid.CD1');
        $id = routeConversation($this->ws, '201000000071')->id;
        $reopen = function (string $msg) use ($id): void {
            inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$id}", ['status' => 'closed'])->assertOk();
            routeWrites($this->number, '201000000071', $msg);
        };

        $this->travel(2)->hours();
        $reopen('wamid.CD2');
        expect(routeSent($this->ws, '201000000071'))->toHaveCount(1);
        $this->travel(11)->hours();
        $reopen('wamid.CD3');
        expect(routeSent($this->ws, '201000000071'))->toHaveCount(2);
    });

    it('answers outside working hours with the away message, and never twice in the cooldown', function (): void {
        routeRules($this->owner['headers'], [
            'hours' => ['enabled' => true, 'days' => ['mon' => [['from' => '12:00', 'to' => '18:00']]]],
            'messages' => ['away' => ['enabled' => true, 'text' => ['ar' => 'إحنا مقفولين دلوقتي، هنرد عليك من 12 الضهر']], 'welcome' => ['enabled' => true, 'text' => ['ar' => 'أهلاً']]],
        ]);

        routeWrites($this->number, '201000000081', 'wamid.A1');
        routeWrites($this->number, '201000000081', 'wamid.A2');
        $sent = routeSent($this->ws, '201000000081');
        expect($sent)->toHaveCount(1)->and(json_decode((string) $sent[0]->body, true)['text']['body'])->toStartWith('إحنا مقفولين')
            ->and(inWs($this->ws, fn () => DB::table('team_auto_messages')->pluck('kind')->all()))->toBe(['away']);

        $this->travelTo(new DateTimeImmutable('2026-12-14 13:00', new DateTimeZone('Africa/Cairo'))); // open now
        routeWrites($this->number, '201000000082', 'wamid.A3');
        expect(inWs($this->ws, fn () => DB::table('team_auto_messages')->orderBy('created_at')->pluck('kind')->all()))->toBe(['away', 'welcome']);
    });

    it('marks the welcome message automatic in the thread, not only as the last message (#553)', function (): void {
        routeRules($this->owner['headers'], ['messages' => ['welcome' => ['enabled' => true, 'text' => ['ar' => 'أهلاً بك']]]]);
        routeWrites($this->number, '201000000095', 'wamid.AU1');
        $c = routeConversation($this->ws, '201000000095');
        $this->travel(1)->minutes();
        inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'au-1'])->postJson("/v1/inbox/conversations/{$c->id}/messages", ['type' => 'text', 'text' => 'تمام'])->assertStatus(202);

        $thread = inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$c->id}/messages")->assertOk()->json('data');
        expect(array_map(fn (array $m): array => [$m['direction'], $m['automatic']], $thread))->toBe([['out', false], ['out', true], ['in', false]]);
    });

    it('never writes to a customer who opted out, and answers each message at most once', function (): void {
        routeRules($this->owner['headers'], ['messages' => ['welcome' => ['enabled' => true, 'text' => ['ar' => 'أهلاً']]]]);
        routeWrites($this->number, '201000000091', 'wamid.S0', 'stop'); // a stop word revokes marketing, and utility with it
        expect(routeSent($this->ws, '201000000091'))->toBe([]);

        routeWrites($this->number, '201000000092', 'wamid.S1');
        $c = routeConversation($this->ws, '201000000092');
        $message = inWs($this->ws, fn () => (string) DB::table('team_auto_messages')->value('inbound_message_id'));
        $again = new CustomerWrote($c->id, $c->contact_id, $this->number->id, $message, 'hi', 'new');
        DB::table('team_auto_messages')->update(['created_at' => now()->subDays(2)]); // past the cooldown: only the message key stops it
        inWs($this->ws, function () use ($again): void {
            RouteConversations::dispatch([$again]);
        });
        expect(routeSent($this->ws, '201000000092'))->toHaveCount(1);
    });
});

/** Conversations that arrived while nobody was online: unassigned, the first one waiting longest. @return list<string> */
function routeBacklog(object $test, int $count, string $prefix = '2010000005'): array
{
    $ids = [];
    foreach (range(1, $count) as $i) {
        routeWrites($test->number, $prefix.str_pad((string) $i, 2, '0', STR_PAD_LEFT), "wamid.B{$prefix}{$i}");
        $ids[] = routeConversation($test->ws, $prefix.str_pad((string) $i, 2, '0', STR_PAD_LEFT))->id;
        $test->travel(1)->minutes();
    }

    return $ids;
}

function routeSweep(string $ws): int
{
    return inWs($ws, fn (): int => app(Assigner::class)->sweep());
}

/** @return array<string, string|null> conversation id => assignee */
function routeAssignees(string $ws, array $ids): array
{
    return inWs($ws, fn (): array => Conversation::query()->whereIn('id', $ids)->pluck('assignee_id', 'id')->all());
}

describe('the backlog sweep (#544)', function (): void {
    it('gives the waiting conversations, oldest first, to an agent who comes online, up to their capacity, then more as they free up', function (): void {
        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'round_robin', 'default_capacity' => 2]]);
        $waiting = routeBacklog($this, 4);
        // a person's choice: assigned to a2 (offline), never moved by the sweep
        inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$waiting[3]}", ['assignee_id' => $this->a2['user']->id])->assertOk();
        expect(routeSweep($this->ws))->toBe(0); // nobody online yet

        // coming online sweeps at once (owner decision 2026-12-18), without waiting for the tick; no capacity of their
        // own: the workspace's default, 2
        routeOnline($this->a1);
        expect(routeAssignees($this->ws, $waiting))->toEqual([$waiting[0] => $this->a1['user']->id, $waiting[1] => $this->a1['user']->id, $waiting[2] => null, $waiting[3] => $this->a2['user']->id])
            ->and(routeSweep($this->ws))->toBe(0); // full: nothing more, nothing moved
        inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$waiting[0]}/assignments")->assertOk()
            ->assertJsonPath('data.0.source', 'auto')->assertJsonPath('data.0.reason', 'backlog');

        // a1 closes one: the next tick gives them the third
        inboxAs($this->a1['headers'])->patchJson("/v1/inbox/conversations/{$waiting[0]}", ['status' => 'closed'])->assertOk();
        $this->artisan('team:tick')->assertSuccessful();
        // (the tick reads across workspaces on the owner connection, which can't see this test's rows: run the sweep too)
        routeSweep($this->ws);
        expect(routeAssignees($this->ws, [$waiting[2]]))->toBe([$waiting[2] => $this->a1['user']->id]);

        // the agent's own capacity wins over the default; the realtime payload carries the load
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['capacity' => 5])->assertOk()
            ->assertJsonPath('data.capacity', 5)->assertJsonPath('data.effective_capacity', 5);
        inboxAs($this->a1['headers'])->putJson('/v1/team/agents/me/status', ['status' => 'away'])->assertOk();
        $event = collect($this->realtime->sent)->where('data.type', 'agent.status_changed')->last();
        expect($event['data'])->toMatchArray(['user_id' => $this->a1['user']->id, 'status' => 'away', 'open_count' => 2, 'capacity' => 5]);
    });

    it('does nothing where assignment is off, and skips agents away, off shift or unable to reply, and snoozed conversations', function (): void {
        $waiting = routeBacklog($this, 2);
        routeOnline($this->a1);
        expect(routeSweep($this->ws))->toBe(0)->and(array_filter(routeAssignees($this->ws, $waiting)))->toBe([]); // the rule is off

        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['shift' => ['mon' => [['from' => '06:00', 'to' => '09:00']]]])->assertOk();
        inboxAs($this->a2['headers'])->putJson('/v1/team/agents/me/status', ['status' => 'away'])->assertOk();
        $readOnly = teammate($this->ws, WorkspaceRole::ReadOnly);
        inWs($this->ws, fn () => Agent::query()->create(['user_id' => $readOnly['user']->id, 'status' => 'online', 'status_changed_at' => now()]));
        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'least_busy']]); // sweeps at once: nobody fits
        expect(array_filter(routeAssignees($this->ws, $waiting)))->toBe([])->and(routeSweep($this->ws))->toBe(0);

        // one conversation is snoozed: it waits until it wakes; back on shift: the change sweeps at once
        inboxAs([...$this->owner['headers']])->postJson("/v1/inbox/conversations/{$waiting[1]}/snooze", ['preset' => 'tomorrow'])->assertOk();
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['shift' => null])->assertOk();
        expect(routeAssignees($this->ws, $waiting))->toEqual([$waiting[0] => $this->a1['user']->id, $waiting[1] => null])->and(routeSweep($this->ws))->toBe(0);
    });

    it('sweeps within a team\'s queue by the team\'s rule even when the workspace\'s is off', function (): void {
        routeOnline($this->a1);
        routeOnline($this->a2);
        $team = inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => 'VIP', 'member_ids' => [$this->a2['user']->id], 'assignment_strategy' => 'round_robin'])->json('data.id');
        $waiting = routeBacklog($this, 2);
        inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$waiting[0]}", ['team_id' => $team])->assertOk(); // assigned on the move
        inWs($this->ws, fn () => Conversation::query()->whereKey($waiting[0])->update(['assignee_id' => null, 'assignment_source' => null]));

        expect(routeSweep($this->ws))->toBe(1)->and(routeAssignees($this->ws, $waiting))->toEqual([$waiting[0] => $this->a2['user']->id, $waiting[1] => null]);
    });

    it('never lets a queue nobody can take from fill the batch and hold up the others', function (): void {
        $waiting = routeBacklog($this, 3); // the rule is off: all wait
        $team = inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => 'Returns', 'member_ids' => [$this->a1['user']->id], 'assignment_strategy' => 'off'])->json('data.id');
        foreach ([$waiting[0], $waiting[1]] as $id) { // the two oldest wait in a team assigned by hand
            inboxAs($this->owner['headers'])->patchJson("/v1/inbox/conversations/{$id}", ['team_id' => $team])->assertOk();
        }
        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'round_robin']]);
        // online without the status endpoint (which sweeps a full batch at once): this test is about the batch's size
        inWs($this->ws, fn () => Agent::query()->create(['user_id' => $this->a1['user']->id, 'status' => 'online', 'status_changed_at' => now()]));

        // a batch of 2: the hand-assigned team's two oldest would fill it, and the workspace's queue would wait forever
        expect(inWs($this->ws, fn (): int => app(Assigner::class)->sweep(2)))->toBe(1)
            ->and(routeAssignees($this->ws, $waiting))->toEqual([$waiting[0] => null, $waiting[1] => null, $waiting[2] => $this->a1['user']->id]);
    });

    it('holds the workspace\'s assignment lock while it sweeps, and never takes a conversation a person took meanwhile', function (): void {
        $waiting = routeBacklog($this, 2); // the rule is off: nothing has taken the lock yet
        routeOnline($this->a1);
        // another session, as a concurrent assignment would: free now
        $other = DB::connection(app(Shards::class)->owner(app(ShardDirectory::class)->of($this->ws)));
        $free = fn (): bool => (bool) $other->selectOne('select pg_try_advisory_xact_lock(hashtextextended(?, 0)) as free', ['team-assign:'.$this->ws])->free;
        expect($free())->toBeTrue();

        // a person takes the oldest one before the sweep reads it: the sweep (at once, as the rule turns on) leaves it
        // with them
        inboxAs($this->a2['headers'])->patchJson("/v1/inbox/conversations/{$waiting[0]}", ['assignee_id' => $this->a2['user']->id])->assertOk();
        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'round_robin']]);
        expect(routeAssignees($this->ws, $waiting))->toEqual([$waiting[0] => $this->a2['user']->id, $waiting[1] => $this->a1['user']->id])
            ->and(routeSweep($this->ws))->toBe(0)
            ->and(inWs($this->ws, fn () => Conversation::query()->whereKey($waiting[0])->value('assignment_source')))->toBe('person');
        // the sweep's transaction (this test's, still open) holds the lock: a concurrent assignment waits for it
        expect($free())->toBeFalse();
    });
});

describe('response-time targets (#231)', function (): void {
    it('gives each wait a due time, stops the clock when a person answers, and marks it overdue', function (): void {
        routeRules($this->owner['headers'], ['response_targets' => ['first_response_minutes' => 15, 'next_response_minutes' => 60, 'business_hours' => false]]);
        routeWrites($this->number, '201000000101', 'wamid.T1');
        $row = inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0');
        expect($row['response'])->toMatchArray(['awaiting_since' => now()->toIso8601String(), 'due_at' => now()->addMinutes(15)->toIso8601String(), 'overdue' => false]);

        $this->travel(16)->minutes();
        inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations?overdue=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.response.overdue', true);
        expect(TickCommand::dueConversations(DB::connection(), 10))->toBe([]); // RLS: the sweep reads on the owner connection
        expect(inWs($this->ws, fn () => app(ResponseTargets::class)->recordBreaches(app(ConversationRouting::class)->markOverdue([$row['id']], $this->ws))))->toBe(1)
            ->and(inWs($this->ws, fn () => app(ConversationRouting::class)->markOverdue([$row['id']], $this->ws)))->toBe([]); // once
        $event = collect($this->realtime->sent)->firstWhere('data.type', 'conversation.response_overdue');
        expect($event['data'])->toMatchArray(['id' => $row['id'], 'due_at' => now()->subMinute()->toIso8601String()]);

        inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'r-1'])->postJson("/v1/inbox/conversations/{$row['id']}/messages", ['type' => 'text', 'text' => 'أهلاً'])->assertStatus(202);
        $after = inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$row['id']}")->json('data.response');
        expect($after)->toBe(['awaiting_since' => null, 'due_at' => null, 'overdue' => false, 'breached_at' => null]);
        inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations?overdue=1')->assertJsonCount(0, 'data');

        // the next wait gets the next-response target
        $this->travel(5)->minutes();
        routeWrites($this->number, '201000000101', 'wamid.T2');
        expect(inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$row['id']}")->json('data.response.due_at'))->toBe(now()->addHour()->toIso8601String());

        // created_at comes from the database's clock, which doesn't travel
        inWs($this->ws, fn () => DB::table('inbox_conversations')->where('id', $row['id'])->update(['created_at' => now()->subMinutes(21)]));
        $stats = inboxAs($this->owner['headers'])->getJson('/v1/team/response-times')->assertOk()->json('data');
        expect($stats)->toMatchArray(['overdue_now' => 0, 'breached' => 1, 'first_response' => ['count' => 1, 'average_seconds' => 16 * 60]]);
        inboxAs($this->a1['headers'])->getJson('/v1/team/response-times')->assertForbidden();
    });

    it('counts targets in working hours', function (): void {
        $this->travelTo(new DateTimeImmutable('2026-12-14 16:50', new DateTimeZone('Africa/Cairo')));
        $day = [['from' => '09:00', 'to' => '17:00']];
        routeRules($this->owner['headers'], [
            'hours' => ['enabled' => true, 'days' => ['mon' => $day, 'tue' => $day]],
            'response_targets' => ['first_response_minutes' => 30],
        ]);
        routeWrites($this->number, '201000000111', 'wamid.H1');

        expect(routeConversation($this->ws, '201000000111')->response_due_at?->toIso8601String())
            ->toBe((new DateTimeImmutable('2026-12-15 09:20', new DateTimeZone('Africa/Cairo')))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM));
    });
});

it('finds quiet agents and overdue waits across workspaces on the owner connection', function (): void {
    $o = DB::connection('owner');
    $ids = ['ws' => (string) Str::uuid7(), 'org' => (string) Str::uuid7(), 'user' => (string) Str::uuid7(), 'contact' => (string) Str::uuid7(), 'conv' => (string) Str::uuid7()];
    $real = now()->toImmutable();
    $o->table('workspaces_organizations')->insert(['id' => $ids['org'], 'name' => 'Tick', 'created_at' => $real, 'updated_at' => $real]);
    $o->table('workspaces')->insert(['id' => $ids['ws'], 'organization_id' => $ids['org'], 'name' => 'Tick', 'slug' => 'tick-'.$ids['ws'], 'created_at' => $real, 'updated_at' => $real]);
    try {
        $o->table('team_agents')->insert(['workspace_id' => $ids['ws'], 'user_id' => $ids['user'], 'status' => 'online', 'last_seen_at' => $real->subMinutes(11), 'status_changed_at' => $real->subHour()]);
        $o->table('contacts_contacts')->insert(['id' => $ids['contact'], 'workspace_id' => $ids['ws'], 'phone' => '201012345678', 'created_at' => $real, 'updated_at' => $real]);
        $o->table('inbox_conversations')->insert(['id' => $ids['conv'], 'workspace_id' => $ids['ws'], 'contact_id' => $ids['contact'], 'last_message_at' => $real, 'last_message_direction' => 'in',
            'last_message_type' => 'text', 'awaiting_since' => $real->subHour(), 'response_due_at' => $real->subMinute()]);

        expect(collect(TickCommand::quietAgents($o, 1000))->where('workspace_id', $ids['ws'])->values()->all())->toBe([['workspace_id' => $ids['ws'], 'user_id' => $ids['user'], 'status' => 'online', 'minutes' => 10]])
            ->and(collect(TickCommand::dueConversations($o, 1000))->where('workspace_id', $ids['ws'])->pluck('id')->all())->toBe([$ids['conv']]);
        expect(TickCommand::backlogWorkspaces($o, 1000))->not->toContain($ids['ws']); // assignment off
        $o->table('team_settings')->insert(['workspace_id' => $ids['ws'], 'auto_away_minutes' => null, 'assignment_strategy' => 'round_robin']); // auto-away off
        expect(collect(TickCommand::quietAgents($o, 1000))->where('workspace_id', $ids['ws'])->all())->toBe([])
            ->and(TickCommand::backlogWorkspaces($o, 1000))->toContain($ids['ws']);
        $o->table('team_agents')->where('workspace_id', $ids['ws'])->update(['status' => 'away']);
        expect(TickCommand::backlogWorkspaces($o, 1000))->not->toContain($ids['ws']); // nobody online
    } finally {
        $o->table('workspaces')->where('id', $ids['ws'])->delete();
        $o->table('workspaces_organizations')->where('id', $ids['org'])->delete();
    }

    $this->artisan('team:tick')->assertSuccessful();
    $this->artisan('team:tick', ['--prune' => true])->assertSuccessful();
});

it('routes a workspace on a second shard', function (): void {
    useSecondShard();
    config(['shards.placement' => 2]);
    try {
        $owner = User::factory()->create();
        $ws = app(CreateWorkspace::class)->handle('Shard Two', $owner->id, app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id)->id;
        expect(shardOf($ws)->getName())->toBe('shard_2');
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws];
        $number = inWs($ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-S2', ['api_key' => 'k']));
        routeRules($headers, ['assignment' => ['strategy' => 'round_robin'], 'messages' => ['welcome' => ['enabled' => true, 'text' => ['en' => 'Hi!']]],
            'response_targets' => ['first_response_minutes' => 5, 'business_hours' => false]]);
        routeOnline(['headers' => $headers]);
        $team = inboxAs($headers)->postJson('/v1/team/teams', ['name' => 'Two', 'member_ids' => [$owner->id]])->assertCreated()->json('data.id');

        routeWrites($number, '201000000201', 'wamid.S2', 'hello', 'PNID-S2');

        $c = inWs($ws, fn () => Conversation::query()->firstOrFail());
        expect($c->assignee_id)->toBe($owner->id)
            ->and($c->response_due_at?->toIso8601String())->toBe(now()->addMinutes(5)->toIso8601String())
            ->and(inWs($ws, fn () => DB::table('team_auto_messages')->count()))->toBe(1)
            ->and(inWs($ws, fn () => Agent::query()->count()))->toBe(1)
            ->and(inWs($ws, fn (): array => [DB::connection()->getName(), DB::table('team_teams')->where('id', $team)->exists()]))->toBe(['shard_2', true]);
        $this->travel(6)->minutes();
        // through the workspace's own connection: with a configured second shard, the rows are in this test's transaction
        expect(inWs($ws, fn (): array => collect(TickCommand::dueConversations(DB::connection(), 100))->pluck('id')->all()))->toContain($c->id);
    } finally {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    }
});

describe('owner decisions 2026-12-18 (#544)', function (): void {
    it('sends at most one automatic message per customer per cooldown, whatever the kind', function (): void {
        routeRules($this->owner['headers'], [
            'hours' => ['enabled' => true, 'days' => ['mon' => [['from' => '12:00', 'to' => '18:00']]]],
            'messages' => ['away' => ['enabled' => true, 'text' => ['ar' => 'إحنا مقفولين دلوقتي']], 'welcome' => ['enabled' => true, 'text' => ['ar' => 'أهلاً']], 'cooldown_hours' => 12],
        ]);
        $reopen = function (string $msg): void {
            inboxAs($this->owner['headers'])->patchJson('/v1/inbox/conversations/'.routeConversation($this->ws, '201000000301')->id, ['status' => 'closed'])->assertOk();
            routeWrites($this->number, '201000000301', $msg);
        };

        routeWrites($this->number, '201000000301', 'wamid.SC1'); // Monday 10:00, closed: the away message
        $this->travelTo(new DateTimeImmutable('2026-12-14 13:00', new DateTimeZone('Africa/Cairo'))); // open now
        $reopen('wamid.SC2'); // a reopened conversation would be welcomed, but the away message went 3 hours ago
        expect(routeSent($this->ws, '201000000301'))->toHaveCount(1)
            ->and(inWs($this->ws, fn () => DB::table('team_auto_messages')->pluck('kind')->all()))->toBe(['away']);

        $this->travelTo(new DateTimeImmutable('2026-12-14 21:30', new DateTimeZone('Africa/Cairo'))); // closed again, still within 12 hours
        routeWrites($this->number, '201000000301', 'wamid.SC3');
        expect(routeSent($this->ws, '201000000301'))->toHaveCount(1);

        $this->travelTo(new DateTimeImmutable('2026-12-21 13:00', new DateTimeZone('Africa/Cairo'))); // a week later, open
        $reopen('wamid.SC4');
        expect(inWs($this->ws, fn () => DB::table('team_auto_messages')->orderBy('created_at')->pluck('kind')->all()))->toBe(['away', 'welcome'])
            ->and(routeSent($this->ws, '201000000301'))->toHaveCount(2);
        // another customer has a cooldown of their own
        routeWrites($this->number, '201000000302', 'wamid.SC5');
        expect(routeSent($this->ws, '201000000302'))->toHaveCount(1);
    });

    it('assigns waiting conversations as soon as an agent comes back or gets more room, without waiting for the tick', function (): void {
        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'round_robin', 'default_capacity' => 1]]);
        routeOnline($this->a1);
        $waiting = routeBacklog($this, 3, '2010000006'); // a1 takes the first on arrival (capacity 1); two wait
        expect(routeAssignees($this->ws, $waiting))->toEqual([$waiting[0] => $this->a1['user']->id, $waiting[1] => null, $waiting[2] => null]);

        // more capacity: the change sweeps at once
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['capacity' => 2])->assertOk();
        expect(routeAssignees($this->ws, [$waiting[1], $waiting[2]]))->toEqual([$waiting[1] => $this->a1['user']->id, $waiting[2] => null]);

        // a2 went away on their own (auto-away) and comes back with a heartbeat: the third goes to them at once
        inWs($this->ws, fn () => Agent::query()->create(['user_id' => $this->a2['user']->id, 'status' => 'away', 'status_source' => 'auto', 'status_changed_at' => now(), 'last_seen_at' => now()]));
        inboxAs($this->a2['headers'])->postJson('/v1/team/agents/me/heartbeat')->assertOk()->assertJsonPath('data.status', 'online');
        expect(routeAssignees($this->ws, [$waiting[2]]))->toEqual([$waiting[2] => $this->a2['user']->id])
            ->and(inWs($this->ws, fn () => DB::table('team_assignment_events')->where('conversation_id', $waiting[2])->value('reason')))->toBe('backlog');
    });

    it('queues no sweep where no rule assigns, and one per workspace at a time where one does', function (): void {
        Queue::fake([SendOutgoingMessage::class, SweepBacklog::class]);
        routeOnline($this->a1); // nothing assigns here
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['capacity' => 3])->assertOk();
        Queue::assertNotPushed(SweepBacklog::class);

        routeRules($this->owner['headers'], ['assignment' => ['strategy' => 'least_busy']]);
        routeOnline($this->a2);
        inboxAs($this->owner['headers'])->patchJson("/v1/team/agents/{$this->a1['user']->id}", ['capacity' => 4])->assertOk();
        // the rule change first; the next two ride on it (unique per workspace while it waits)
        Queue::assertPushed(SweepBacklog::class, 1);
        Queue::assertPushed(SweepBacklog::class, fn (SweepBacklog $job): bool => $job->workspaceId === $this->ws);
        // an agent going away or offline frees nobody's room for the waiting: no sweep for that
        inboxAs($this->a2['headers'])->putJson('/v1/team/agents/me/status', ['status' => 'away'])->assertOk();
        Queue::assertPushed(SweepBacklog::class, 1);
    });
});
