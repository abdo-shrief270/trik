<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Platform\Domain\PlatformRole;
use Modules\Workspaces\Domain\WorkspaceRole;
use Tests\TestCase;

require_once __DIR__.'/../PlatformHelpers.php';

beforeEach(function (): void {
    $this->seller = ownerWithWorkspace('Laila Store');
    $this->supportUser = paUser(PlatformRole::Support);
    $this->supportUser['user']->forceFill(['name' => 'Mona Adel'])->save();
    $this->support = paSignIn($this->supportUser);
});

function asMember(array $who): TestCase
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders($who['headers']);
}

function grant(array $seller, array $body): TestResponse
{
    return asMember($seller)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/v1/workspace/support-access', $body);
}

function workspaceAudit(string $ws): array
{
    return inWs($ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $ws)->where('action', 'like', 'support_access.%')->orderBy('created_at')->pluck('action')->all());
}

describe('support access grants (#428)', function (): void {
    it('lets the owner grant, replace and revoke access, all in the workspace audit log', function (): void {
        asMember($this->seller)->getJson('/v1/workspace/support-access')->assertOk()->assertJsonPath('data.active', null);
        grant($this->seller, ['mode' => 'view', 'duration' => '1h'])->assertCreated()
            ->assertJsonPath('data.active.mode', 'view')->assertJsonPath('data.active.granted_by', $this->seller['user']->name);
        $d = grant($this->seller, ['mode' => 'act', 'duration' => '24h'])->assertCreated()->json('data');
        expect($d['active']['mode'])->toBe('act')
            ->and(abs(now()->addDay()->diffInSeconds($d['active']['expires_at'])))->toBeLessThan(5)
            ->and($d['history'])->toHaveCount(2)
            ->and($d['history'][1]['revoked_at'])->not->toBeNull();

        asMember($this->seller)->deleteJson('/v1/workspace/support-access')->assertOk()->assertJsonPath('data.active', null);
        asMember($this->seller)->deleteJson('/v1/workspace/support-access')->assertStatus(409)->assertJsonPath('code', 'no-support-access');
        expect(workspaceAudit($this->seller['workspace']))->toBe(['support_access.granted', 'support_access.granted', 'support_access.revoked']);
    });

    it('ends by itself, and a new grant works after', function (): void {
        grant($this->seller, ['mode' => 'view', 'duration' => '1h'])->assertCreated();
        $this->travel(61)->minutes();
        asMember($this->seller)->getJson('/v1/workspace/support-access')->assertOk()->assertJsonPath('data.active', null);
        grant($this->seller, ['mode' => 'view', 'duration' => '7d'])->assertCreated()->assertJsonPath('data.active.mode', 'view');
    });

    it('is only for people who manage the team, with an idempotency key, and known choices', function (): void {
        $agent = teammate($this->seller['workspace'], WorkspaceRole::Agent);
        asMember($agent)->getJson('/v1/workspace/support-access')->assertForbidden();
        grant($agent, ['mode' => 'view', 'duration' => '1h'])->assertForbidden();
        asMember($this->seller)->postJson('/v1/workspace/support-access', ['mode' => 'view', 'duration' => '1h'])->assertStatus(400);
        grant($this->seller, ['mode' => 'admin', 'duration' => '30d'])->assertUnprocessable()->assertJsonValidationErrors(['mode', 'duration']);
    });

    it('lets Trik support ask with a link that opens the grant screen, once, for 48 hours, in that workspace only', function (): void {
        $ws = $this->seller['workspace'];
        paAs($this->support)->postJson("/v1/admin/workspaces/{$ws}/support-access/request", ['mode' => 'view', 'duration' => '1h', 'reason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $link = paAs($this->support)->postJson("/v1/admin/workspaces/{$ws}/support-access/request", [
            'mode' => 'view', 'duration' => '1h', 'message' => 'To fix ticket #2291', 'reason' => 'ticket #2291',
        ])->assertCreated()->json('data.link');
        expect($link)->toContain("/settings/team?workspace={$ws}&support_request=");
        $token = Str::after($link, 'support_request=');

        paAs($this->support)->getJson("/v1/admin/workspaces/{$ws}")->assertJsonPath('data.support_access.pending_request.requested_by', 'Mona')
            ->assertJsonPath('data.support_access.active', null);
        asMember($this->seller)->getJson("/v1/workspace/support-access/requests/{$token}")->assertOk()
            ->assertJson(['data' => ['mode' => 'view', 'duration' => '1h', 'message' => 'To fix ticket #2291', 'requested_by' => 'Mona']]);

        // someone else's workspace can't use it
        $other = ownerWithWorkspace('Nour');
        asMember($other)->getJson("/v1/workspace/support-access/requests/{$token}")->assertStatus(410);
        grant($other, ['mode' => 'act', 'duration' => '7d', 'request' => $token])->assertStatus(410);

        grant($this->seller, ['mode' => 'view', 'duration' => '1h', 'request' => $token])->assertCreated();
        grant($this->seller, ['mode' => 'view', 'duration' => '1h', 'request' => $token])->assertStatus(410)->assertJsonPath('code', 'support-request-expired');
        paAs($this->support)->getJson("/v1/admin/workspaces/{$ws}")->assertJsonPath('data.support_access.active.mode', 'view')
            ->assertJsonPath('data.support_access.pending_request', null);
        expect(workspaceAudit($ws))->toBe(['support_access.requested', 'support_access.granted']);

        // a request expires after 48 hours
        $late = Str::after(paAs($this->support)->postJson("/v1/admin/workspaces/{$ws}/support-access/request", ['mode' => 'view', 'duration' => '1h', 'reason' => 'again'])->json('data.link'), 'support_request=');
        $this->travel(49)->hours();
        asMember($this->seller)->getJson("/v1/workspace/support-access/requests/{$late}")->assertStatus(410);
        expect(Catalog::table('platform_audit_events')->where('action', 'support_access.requested')->count())->toBe(2);
    });

    it('lets only support staff ask', function (): void {
        $finance = paSignIn(paUser(PlatformRole::Finance));
        paAs($finance)->postJson("/v1/admin/workspaces/{$this->seller['workspace']}/support-access/request", ['mode' => 'view', 'duration' => '1h', 'reason' => 'x x x'])->assertForbidden();
        paAs($this->support)->postJson('/v1/admin/workspaces/'.Str::uuid7().'/support-access/request', ['mode' => 'view', 'duration' => '1h', 'reason' => 'x x x'])->assertNotFound();
    });
});

describe('internal notes (#429)', function (): void {
    it('keeps staff-only notes on workspaces and users, newest first, audited without their text', function (): void {
        $ws = ['subject_type' => 'workspace', 'subject_id' => $this->seller['workspace']];
        paAs($this->support)->postJson('/v1/admin/notes?'.http_build_query($ws), ['body' => 'Called: number went RED, promised a check by 5pm.'])->assertCreated()
            ->assertJsonPath('data.author', $this->supportUser['user']->email);
        paAs($this->support)->postJson('/v1/admin/notes?'.http_build_query($ws), ['body' => 'Fixed the template; she is happy.'])->assertCreated();
        expect(paAs($this->support)->getJson('/v1/admin/notes?'.http_build_query($ws))->assertOk()->json('data.*.body'))
            ->toBe(['Fixed the template; she is happy.', 'Called: number went RED, promised a check by 5pm.']);

        $user = ['subject_type' => 'user', 'subject_id' => $this->seller['user']->id];
        paAs($this->support)->postJson('/v1/admin/notes?'.http_build_query($user), ['body' => 'Prefers Arabic, mornings.'])->assertCreated();
        paAs($this->support)->postJson('/v1/admin/notes?'.http_build_query(['subject_type' => 'user', 'subject_id' => (string) Str::uuid7()]), ['body' => 'x x'])->assertNotFound();
        paAs($this->support)->getJson('/v1/admin/notes?subject_type=order&subject_id='.Str::uuid7())->assertUnprocessable();

        expect(Catalog::table('platform_audit_events')->where('action', 'note.added')->count())->toBe(3)
            ->and(Catalog::table('platform_audit_events')->where('action', 'note.added')->pluck('data')->implode(' '))->not->toContain('promised');
        paAs(paSignIn(paUser(PlatformRole::Finance)))->getJson('/v1/admin/notes?'.http_build_query($ws))->assertForbidden();
        asMember($this->seller)->getJson('/v1/admin/notes?'.http_build_query($ws))->assertNotFound(); // sellers never reach them
    });
});
