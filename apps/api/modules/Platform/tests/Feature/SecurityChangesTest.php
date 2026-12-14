<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Infrastructure\Models\AuditEvent;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;

require_once __DIR__.'/../PlatformHelpers.php';

/* HQ views for support (#515): password resets in the audit log, target filters, a user's security changes. */

beforeEach(function (): void {
    Notification::fake();
    $this->admin = paSignIn(paUser(PlatformRole::Admin));
    $this->seller = ownerWithWorkspace('Mona Store');
    $this->user = $this->seller['user'];
});

function resetPassword(User $user, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->postJson('/v1/auth/reset-password', [
        'token' => $token ?? Password::createToken($user), 'email' => $user->email,
        'password' => 'brand-new-pass-1', 'password_confirmation' => 'brand-new-pass-1',
    ]);
}

describe('a password reset in the platform audit log (F1)', function (): void {
    it('records one row: actor system, the user as target, no token, password or IP', function (): void {
        $token = Password::createToken($this->user);
        resetPassword($this->user, $token)->assertOk();

        $rows = AuditEvent::query()->where('action', 'user.password_reset')->get();
        expect($rows)->toHaveCount(1);
        $row = $rows->first();
        expect($row->actor)->toBe('system')
            ->and($row->target_type)->toBe('user')->and($row->target_id)->toBe($this->user->id)
            ->and($row->staff_user_id)->toBeNull()->and($row->workspace_id)->toBeNull()
            ->and($row->request)->toBe(['via' => 'password_reset'])
            ->and($row->data)->toBe([]);
        $raw = json_encode(Catalog::table('platform_audit_events')->where('id', $row->id)->first());
        expect($raw)->not->toContain($token)->not->toContain('brand-new-pass-1')->not->toContain('127.0.0.1');
    });

    it('records nothing when the reset fails', function (): void {
        resetPassword($this->user, 'bogus')->assertJsonValidationErrors('email');
        app('auth')->forgetGuards();
        $this->flushHeaders()->postJson('/v1/auth/reset-password', ['token' => Password::createToken($this->user), 'email' => $this->user->email,
            'password' => 'short', 'password_confirmation' => 'short'])->assertUnprocessable();

        expect(AuditEvent::query()->where('action', 'user.password_reset')->exists())->toBeFalse();
    });

    it('rolls the reset back when the audit row can\'t be written', function (): void {
        $old = $this->user->password;
        DB::statement('create temp table platform_audit_events (id uuid)'); // shadows the real table for this session: inserts fail
        try {
            resetPassword($this->user)->assertServerError();
        } finally {
            DB::statement('drop table pg_temp.platform_audit_events');
        }
        expect($this->user->fresh()->password)->toBe($old)
            ->and($this->user->tokens()->count())->toBe(1); // still signed in: nothing of the reset committed
    })->skip(fn (): bool => DB::connection()->getName() !== Catalog::connection()->getName(), 'needs the catalog as the default connection');

    it('shows the last password reset, email change and two-step reset on the user page', function (): void {
        $this->user->createToken('phone');
        paAs($this->admin)->getJson("/v1/admin/users/{$this->user->id}")->assertOk()
            ->assertJsonPath('data.password_reset_at', null)->assertJsonPath('data.email_changed_at', null)->assertJsonPath('data.two_factor_reset_at', null)
            ->assertJsonPath('data.tokens.0.created_at', fn (?string $v): bool => $v !== null);

        $this->travel(1)->minutes();
        resetPassword($this->user)->assertOk();
        $resetAt = now()->toIso8601String();
        $this->travel(1)->minutes();
        paAs($this->admin)->postJson("/v1/admin/users/{$this->user->id}/change-email", ['reason' => 'typo', 'email' => 'mona.new@example.com'])->assertOk();
        paAs($this->admin)->postJson("/v1/admin/users/{$this->user->id}/reset-two-factor", ['reason' => 'lost phone', 'identity_checks' => ['email_code' => true, 'whatsapp_code' => true]])->assertOk();
        $later = now()->toIso8601String();
        $this->user->refresh();

        // another user's changes never show here
        $other = User::factory()->create();
        resetPassword($other)->assertOk();

        paAs($this->admin)->getJson("/v1/admin/users/{$this->user->id}")->assertOk()
            ->assertJsonPath('data.password_reset_at', $resetAt)
            ->assertJsonPath('data.email_changed_at', $later)
            ->assertJsonPath('data.two_factor_reset_at', $later);
    });
});

describe('the audit log by target (F2)', function (): void {
    beforeEach(function (): void {
        $u = $this->user->id;
        $this->oldEmail = $this->user->email;
        paAs($this->admin)->postJson("/v1/admin/users/{$u}/change-email", ['reason' => 'typo', 'email' => 'mona.new@example.com'])->assertOk();
        paAs($this->admin)->postJson("/v1/admin/users/{$u}/reset-two-factor", ['reason' => 'lost phone', 'identity_checks' => ['email_code' => true, 'whatsapp_code' => true]])->assertOk();
        paAs($this->admin)->postJson('/v1/admin/notes', ['subject_type' => 'user', 'subject_id' => $u, 'body' => 'called <b>twice</b>'])->assertCreated();
        resetPassword($this->user->refresh())->assertOk();
        $other = ownerWithWorkspace('Other');
        paAs($this->admin)->postJson("/v1/admin/users/{$other['user']->id}/revoke-sessions", ['reason' => 'other account'])->assertOk();
        $this->other = $other;
    });

    it('filters by target, with an allow-listed data summary', function (): void {
        $rows = paAs($this->admin)->getJson("/v1/admin/audit?target_type=user&target_id={$this->user->id}")->assertOk()->json('data');

        expect(collect($rows)->pluck('action')->all())->toBe(['user.password_reset', 'note.added', 'user.two_factor_reset', 'user.email_changed'])
            ->and(collect($rows)->pluck('target.id')->unique()->all())->toBe([$this->user->id]);
        $by = collect($rows)->keyBy('action');
        expect($by['user.email_changed']['data_summary'])->toBe(['from' => $this->oldEmail, 'to' => 'mona.new@example.com'])
            ->and($by['user.two_factor_reset']['data_summary'])->toBe(['identity_checks' => 'email_code, whatsapp_code'])
            ->and($by['note.added']['data_summary'])->toBeNull() // a note id isn't on the list
            ->and($by['user.password_reset']['data_summary'])->toBeNull();

        // target_id alone, and a workspace target
        expect(paAs($this->admin)->getJson("/v1/admin/audit?target_id={$this->other['user']->id}")->json('data.*.action'))->toBe(['user.sessions_revoked']);
        expect(paAs($this->admin)->getJson("/v1/admin/audit?target_type=workspace&target_id={$this->user->id}")->json('data'))->toBe([]);
    });

    it('summarises only from, to, identity_checks, role and status, as plain strings', function (): void {
        expect(PlatformAudit::dataSummary(['note' => 'x', 'email' => 'a@b.c', 'ids' => [1, 2], 'role' => 'support', 'status' => 200]))
            ->toBe(['role' => 'support', 'status' => '200'])
            ->and(PlatformAudit::dataSummary(['from' => '<img src=x onerror=alert(1)>', 'to' => str_repeat('a', 300)]))
            ->toBe(['from' => '<img src=x onerror=alert(1)>', 'to' => str_repeat('a', 200)]) // text, rendered as text by HQ
            ->and(PlatformAudit::dataSummary(['identity_checks' => ['email_code' => true, 'whatsapp_code' => false]]))->toBe(['identity_checks' => 'email_code'])
            ->and(PlatformAudit::dataSummary(['status' => ['nested' => ['deep' => 'x']], 'role' => null]))->toBeNull()
            ->and(PlatformAudit::dataSummary([]))->toBeNull();
    });

    it('validates the filters and records them on the request row', function (): void {
        paAs($this->admin)->getJson('/v1/admin/audit?target_id='.str_repeat('a', 65))->assertUnprocessable();
        paAs($this->admin)->getJson('/v1/admin/audit?target_type='.str_repeat('a', 41))->assertUnprocessable();
        paAs($this->admin)->getJson("/v1/admin/audit?target_type=user&target_id={$this->user->id}")->assertOk();

        $request = AuditEvent::query()->where('action', 'request')->get()->first(fn (AuditEvent $e): bool => ($e->data['route'] ?? null) === 'platform.audit.index' && $e->data['status'] === 200);
        expect($request?->data['query'])->toEqual(['target_type' => 'user', 'target_id' => $this->user->id]);
    });

    it('uses the target index', function (): void {
        expect(Catalog::table('pg_indexes')->where('indexname', 'platform_audit_events_target_idx')->exists())->toBeTrue();
        Catalog::connection()->statement('set local enable_seqscan = off'); // tiny tables: make the planner show it can use the index
        $plan = collect(Catalog::select('explain (costs off) select * from platform_audit_events where target_id = ? order by at desc limit 25', [$this->user->id]))
            ->map(fn (object $r): string => (string) array_values((array) $r)[0])->implode("\n");
        expect($plan)->toContain('target_id_at_idx'); // the partitions' copies of platform_audit_events_target_idx
    });

    describe('one user\'s security changes (platform.users.audit)', function (): void {
        it('lets support read one user\'s security rows, and nothing else', function (): void {
            $support = paSignIn(paUser(PlatformRole::Support));
            paAs($support)->getJson('/v1/admin/audit')->assertForbidden();
            paAs($support)->getJson("/v1/admin/audit?target_type=user&target_id={$this->user->id}")->assertForbidden();

            $res = paAs($support)->getJson("/v1/admin/users/{$this->user->id}/audit")->assertOk();
            expect($res->json('data.*.action'))->toBe(['user.password_reset', 'user.two_factor_reset', 'user.email_changed']) // no note, no requests
                ->and(array_keys($res->json('data.0')))->toEqualCanonicalizing(['id', 'at', 'actor', 'action', 'reason', 'data_summary'])
                ->and($res->json('data.0.actor'))->toBe('system')
                ->and($res->json('data.1.data_summary'))->toBe(['identity_checks' => 'email_code, whatsapp_code'])
                ->and($res->json('data.1.reason'))->toBe('lost phone')
                ->and($res->getContent())->not->toContain('127.0.0.1')->not->toContain('user_agent');

            // the action filter, and another user's rows never come back through this user's path
            expect(paAs($support)->getJson("/v1/admin/users/{$this->user->id}/audit?action=user.email_changed")->json('data.*.action'))->toBe(['user.email_changed']);
            expect(paAs($support)->getJson("/v1/admin/users/{$this->user->id}/audit?target_id={$this->other['user']->id}")->json('data.*.action'))
                ->not->toContain('user.sessions_revoked');
            expect(paAs($support)->getJson("/v1/admin/users/{$this->other['user']->id}/audit")->json('data.*.action'))->toBe(['user.sessions_revoked']);
        });

        it('refuses other actions, unknown users and other roles', function (): void {
            $support = paSignIn(paUser(PlatformRole::Support));
            paAs($support)->getJson("/v1/admin/users/{$this->user->id}/audit?action=note.added")->assertUnprocessable();
            paAs($support)->getJson("/v1/admin/users/{$this->user->id}/audit?action=request")->assertUnprocessable();
            paAs($support)->getJson('/v1/admin/users/'.Str::uuid().'/audit')->assertNotFound();
            paAs($support)->getJson('/v1/admin/users/not-a-uuid/audit')->assertNotFound();

            foreach ([PlatformRole::Engineer, PlatformRole::Finance] as $role) {
                paAs(paSignIn(paUser($role)))->getJson("/v1/admin/users/{$this->user->id}/audit")->assertForbidden();
            }
            paAs($this->admin)->getJson("/v1/admin/users/{$this->user->id}/audit")->assertOk();
            paAs(paSignIn(paUser(PlatformRole::Owner)))->getJson("/v1/admin/users/{$this->user->id}/audit")->assertOk();

            // a seller (even about their own account) and nobody get the admin API's 404
            app('auth')->forgetGuards();
            $this->flushHeaders()->withHeaders($this->seller['headers'])->getJson("/v1/admin/users/{$this->user->id}/audit")->assertNotFound();
            app('auth')->forgetGuards();
            $this->flushHeaders()->getJson("/v1/admin/users/{$this->user->id}/audit")->assertNotFound();
        });
    });
});

describe('a workspace\'s numbers (F4)', function (): void {
    it('shows when each number was connected', function (): void {
        app(TenantContext::class)->run($this->seller['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-F4', ['api_key' => 'k']));
        paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->seller['workspace']}")->assertOk()
            ->assertJsonPath('data.numbers.0.connected_at', fn (?string $v): bool => $v !== null && strtotime($v) !== false);
    });

    it('shows it for a workspace on a second shard', function (): void {
        useSecondShard();
        config(['shards.placement' => 2]);
        try {
            $owner = User::factory()->create();
            $ws = app(CreateWorkspace::class)->handle('Shard Two', $owner->id, app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id)->id;
            expect(shardOf($ws)->getName())->toBe('shard_2');
            app(TenantContext::class)->run($ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-F4-S2', ['api_key' => 'k']));
            app(TenantContext::class)->forget();
            paAs($this->admin)->getJson("/v1/admin/workspaces/{$ws}")->assertOk()
                ->assertJsonPath('data.numbers.0.connected_at', fn (?string $v): bool => $v !== null);
        } finally {
            app(TenantContext::class)->forget();
            if (! secondShardIsConfigured()) {
                DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
            }
            leaveSecondShard();
        }
    });
});
