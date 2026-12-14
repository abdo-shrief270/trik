<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Platform\Domain\PlatformRole;
use Modules\Support\Infrastructure\Notifications\TicketReplied;
use Tests\TestCase;

require_once __DIR__.'/../../../Platform/tests/PlatformHelpers.php';

beforeEach(function (): void {
    Notification::fake();
    $this->seller = ownerWithWorkspace('Laila Store');
    $this->agentUser = paUser(PlatformRole::Support);
    $this->agentUser['user']->forceFill(['name' => 'Mona Adel'])->save();
    $this->agent = paSignIn($this->agentUser);
});

function seller(array $who, bool $withWorkspace = true): TestCase
{
    app('auth')->forgetGuards();
    $headers = $who['headers'];
    if (! $withWorkspace) {
        unset($headers['X-Workspace-Id']);
    }

    return test()->flushHeaders()->withHeaders([...$headers, 'Idempotency-Key' => (string) Str::uuid()]);
}

function openTicket(array $who, array $extra = []): TestResponse
{
    return seller($who)->postJson('/v1/support/tickets', [
        'subject' => 'الأوردرات مش بتتأكد', 'body' => 'من امبارح رسالة التأكيد مش بتوصل للعملاء',
        'context' => ['route' => '/confirmations', 'app_version' => '1.4.0', 'problem_code' => 'send-failed', 'request_id' => '01J9ZK3Q7R'], ...$extra,
    ]);
}

describe('sellers contact support (D1)', function (): void {
    it('opens a request about their workspace, with diagnostic context, and sees only their own', function (): void {
        $t = openTicket($this->seller)->assertCreated()->json('data');
        expect($t)->toMatchArray(['status' => 'new', 'channel' => 'app', 'workspace_id' => $this->seller['workspace']])
            ->and($t['events'])->toHaveCount(1)->and($t['events'][0]['author_type'])->toBe('seller');
        $ctx = json_decode((string) Catalog::table('support_tickets')->where('id', $t['id'])->value('context'), true);
        expect($ctx)->toMatchArray(['route' => '/confirmations', 'problem_code' => 'send-failed', 'request_id' => '01J9ZK3Q7R'])->toHaveKey('user_agent');

        seller($this->seller)->getJson('/v1/support/tickets')->assertOk()->assertJsonPath('data.0.id', $t['id']);
        $other = ownerWithWorkspace('Nour');
        seller($other)->getJson("/v1/support/tickets/{$t['id']}")->assertNotFound();
        seller($other)->postJson("/v1/support/tickets/{$t['id']}/messages", ['body' => 'hi'])->assertNotFound();
        seller($other)->getJson('/v1/support/tickets')->assertOk()->assertJsonPath('data', []);

        // a workspace they aren't in isn't attached; unknown context keys are refused
        $x = seller($other)->withHeader('X-Workspace-Id', $this->seller['workspace'])->postJson('/v1/support/tickets', ['subject' => 'Hello there', 'body' => 'A question'])->assertCreated();
        expect($x->json('data.workspace_id'))->toBeNull();
        openTicket($this->seller, ['context' => ['customer_phone' => '201012345678']])->assertUnprocessable();
        seller($this->seller)->withoutHeader('Idempotency-Key')->postJson('/v1/support/tickets', ['subject' => 'abc', 'body' => 'abc'])->assertStatus(400);
    });

    it('limits requests to 10 an hour per seller', function (): void {
        foreach (range(1, 10) as $i) {
            seller($this->seller)->postJson('/v1/support/tickets', ['subject' => "Question {$i}", 'body' => 'Hello'])->assertCreated();
        }
        seller($this->seller)->postJson('/v1/support/tickets', ['subject' => 'One more', 'body' => 'Hello'])->assertStatus(429);
    });
});

describe('the desk (D1, D2)', function (): void {
    it('answers a seller: the reply waits on them, emails them, names the agent by first name, and notes stay internal', function (): void {
        $id = openTicket($this->seller)->json('data.id');
        $q = paAs($this->agent)->getJson('/v1/admin/desk/tickets?view=unassigned')->assertOk();
        expect($q->json('data.0.id'))->toBe($id)->and($q->json('meta.counts'))->toBe(['mine' => 0, 'unassigned' => 1, 'open' => 1]);

        paAs($this->agent)->postJson("/v1/admin/desk/tickets/{$id}/messages", ['body' => 'Number quality is RED since 18:00; checking the template.', 'internal' => true])->assertCreated();
        $d = paAs($this->agent)->postJson("/v1/admin/desk/tickets/{$id}/messages", ['body' => 'أهلاً يا ليلى، شايفين المشكلة وبنظبطها.'])->assertCreated()->json('data');
        expect($d['status'])->toBe('waiting')->and($d['assignee']['id'])->toBe($this->agentUser['user']->id)->and($d['first_response_at'])->not->toBeNull();
        Notification::assertSentOnDemand(TicketReplied::class, fn (TicketReplied $n, array $c, object $to) => $to->routes['mail'] === $this->seller['user']->email && $n->locale === 'ar'); // in the seller's language (#89)
        expect(paAs($this->agent)->getJson('/v1/admin/desk/tickets?view=mine')->json('meta.counts.mine'))->toBe(1);

        $mine = seller($this->seller)->getJson("/v1/support/tickets/{$id}")->assertOk()->json('data');
        expect(collect($mine['events'])->pluck('kind')->unique()->all())->toBe(['message'])
            ->and($mine['events'][1]['author'])->toBe('Mona')
            ->and(json_encode($mine))->not->toContain($this->agentUser['user']->email)->not->toContain('RED since');

        seller($this->seller)->postJson("/v1/support/tickets/{$id}/messages", ['body' => 'تمام، أعمل إيه؟'])->assertOk()->assertJsonPath('data.status', 'open');
        paAs($this->agent)->patchJson("/v1/admin/desk/tickets/{$id}", ['status' => 'solved', 'reason' => 'confirmation'])->assertOk()->assertJsonPath('data.status', 'solved');
        seller($this->seller)->postJson("/v1/support/tickets/{$id}/messages", ['body' => 'رجعت تاني'])->assertOk()->assertJsonPath('data.status', 'open');
        paAs($this->agent)->patchJson("/v1/admin/desk/tickets/{$id}", ['status' => 'closed'])->assertOk();
        seller($this->seller)->postJson("/v1/support/tickets/{$id}/messages", ['body' => 'again'])->assertStatus(409)->assertJsonPath('code', 'ticket-closed');
        expect(Catalog::table('platform_audit_events')->where('action', 'ticket.updated')->count())->toBe(2);
    });

    it('shows the seller panel with account metadata, and finds tickets by number or email', function (): void {
        $t = openTicket($this->seller)->json('data');
        $d = paAs($this->agent)->getJson("/v1/admin/desk/tickets/{$t['id']}")->assertOk()->json('data');
        expect($d['seller']['user'])->toMatchArray(['email' => $this->seller['user']->email, 'two_factor' => false])
            ->and($d['seller']['workspace'])->toMatchArray(['name' => 'Laila Store', 'role' => 'owner', 'support_access' => null])
            ->and($d['context']['problem_code'])->toBe('send-failed');
        expect(paAs($this->agent)->getJson('/v1/admin/desk/tickets?view=all&q=%23'.$t['number'])->json('data.*.id'))->toBe([$t['id']]);
        expect(paAs($this->agent)->getJson('/v1/admin/desk/tickets?view=all&q='.urlencode($this->seller['user']->email))->json('data.*.id'))->toBe([$t['id']]);
        expect(paAs($this->agent)->getJson('/v1/admin/desk/tickets?view=all&q=nobody-here')->json('data'))->toBe([]);
    });

    it('lets agents take tickets, leads and admins assign them, and engineers only read', function (): void {
        $id = openTicket($this->seller)->json('data.id');
        $other = paUser(PlatformRole::Support);
        paAs($this->agent)->patchJson("/v1/admin/desk/tickets/{$id}", ['assignee_id' => $this->agentUser['user']->id])->assertOk();
        paAs($this->agent)->patchJson("/v1/admin/desk/tickets/{$id}", ['assignee_id' => $other['user']->id])->assertForbidden();

        $admin = paSignIn(paUser(PlatformRole::Admin));
        paAs($admin)->patchJson("/v1/admin/desk/tickets/{$id}", ['assignee_id' => $other['user']->id])->assertOk()->assertJsonPath('data.assignee.id', $other['user']->id);
        paAs($admin)->patchJson("/v1/admin/desk/tickets/{$id}", ['assignee_id' => $this->seller['user']->id])->assertUnprocessable()->assertJsonValidationErrors('assignee_id');
        expect(collect(paAs($admin)->getJson('/v1/admin/desk/agents')->json('data'))->pluck('id'))->toContain($other['user']->id);

        $engineer = paSignIn(paUser(PlatformRole::Engineer));
        paAs($engineer)->getJson("/v1/admin/desk/tickets/{$id}")->assertOk();
        paAs($engineer)->postJson("/v1/admin/desk/tickets/{$id}/messages", ['body' => 'hi'])->assertForbidden();
        paAs(paSignIn(paUser(PlatformRole::Finance)))->getJson('/v1/admin/desk/tickets')->assertForbidden();

        app('auth')->forgetGuards();
        test()->flushHeaders()->withHeaders($this->seller['headers'])->getJson('/v1/admin/desk/tickets')->assertNotFound();
    });
});
