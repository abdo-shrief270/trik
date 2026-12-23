<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Identity\Application\AccountAdministration;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Domain\PlatformRole;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\Workspaces\Application\AuditLog;

require_once __DIR__.'/../PlatformHelpers.php';

/*
 * The APIs the refreshed Trik HQ screens need (ui-refresh API-HQ): workspaces list, the workspace tabs, users,
 * audit, deletions, staff, health and the status page history. Metadata only, never message text.
 */

beforeEach(function (): void {
    Notification::fake();
    $this->staffUser = paUser(PlatformRole::Admin);
    $this->admin = paSignIn($this->staffUser);
    $this->seller = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->seller['workspace'];
});

/** A subscription row on the workspace's shard (Billing writes these through its own flows; here only the state matters). */
function hqSubscription(string $ws, string $status, array $extra = []): void
{
    inWs($ws, fn () => DB::table('billing_subscriptions')->insert([
        'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'plan' => 'growth', 'status' => $status,
        'anchor_at' => now(), 'period_start' => now()->subDays(3), 'period_end' => now()->addDays(27), 'term_ends_at' => now()->addDays(27),
        'terms' => json_encode(['key' => 'growth', 'name_en' => 'Growth', 'name_ar' => 'النمو', 'monthly_price' => 149900, 'annual_discount_percent' => 20]),
        ...$extra,
    ]));
}

describe('workspaces list (H2)', function (): void {
    it('shows the plan, the state, the last activity and why a workspace needs a look, and filters by them', function (): void {
        hqSubscription($this->ws, 'past_due', ['past_due_since' => now()->subDay()]);
        $trial = ownerWithWorkspace('Kenz Kids');
        hqSubscription($trial['workspace'], 'trialing', ['trial_ends_at' => now()->addDays(9)]);
        $none = ownerWithWorkspace('Sukkar Bakery');
        Catalog::table('workspaces')->where('id', $none['workspace'])->update(['created_at' => now()->subDays(3)]);
        $this->seller['user']->tokens()->update(['last_used_at' => now()->subMinutes(2)]);

        $rows = collect(paAs($this->admin)->getJson('/v1/admin/workspaces')->assertOk()->json('data'))->keyBy('id');
        expect($rows[$this->ws])->toMatchArray(['plan' => 'growth', 'plan_name' => 'Growth', 'state' => 'past_due'])
            ->and($rows[$this->ws]['needs_look'])->toContain('past_due')
            ->and($rows[$this->ws]['last_active_at'])->not->toBeNull() // the owner's last token use
            ->and($rows[$trial['workspace']]['last_active_at'])->toBeNull()
            ->and($rows[$trial['workspace']])->toMatchArray(['state' => 'trial', 'needs_look' => []])
            ->and($rows[$none['workspace']])->toMatchArray(['plan' => null, 'state' => 'no_plan'])
            ->and($rows[$none['workspace']]['needs_look'])->toContain('no_number');

        expect(paAs($this->admin)->getJson('/v1/admin/workspaces?state=past_due')->json('data.*.id'))->toBe([$this->ws])
            ->and(paAs($this->admin)->getJson('/v1/admin/workspaces?state=trial')->json('data.*.id'))->toBe([$trial['workspace']])
            ->and(paAs($this->admin)->getJson('/v1/admin/workspaces?plan=none')->json('data.*.id'))->toContain($none['workspace'])->not->toContain($this->ws)
            ->and(paAs($this->admin)->getJson('/v1/admin/workspaces?needs_look=1')->json('data.*.id'))->toContain($this->ws)->not->toContain($trial['workspace']);
        paAs($this->admin)->getJson('/v1/admin/workspaces?state=bogus')->assertUnprocessable();
        paAs($this->admin)->getJson('/v1/admin/workspaces?plan=DROP%20TABLE')->assertUnprocessable();
    });

    it('loads more: workspaces and users page by page, with a filter too, each row once', function (): void {
        foreach (['Kenz Kids', 'Nile Shoes', 'Roots Coffee'] as $name) {
            hqSubscription(ownerWithWorkspace($name)['workspace'], 'active');
        }
        foreach (['/v1/admin/workspaces?', '/v1/admin/workspaces?state=active&', '/v1/admin/users?', '/v1/admin/users?filter=no_two_factor&'] as $path) {
            $all = paAs($this->admin)->getJson("{$path}per_page=100")->assertOk()->json('data.*.id');
            $paged = [];
            $cursor = null;
            do {
                $page = paAs($this->admin)->getJson("{$path}per_page=2".($cursor !== null ? '&cursor='.urlencode($cursor) : ''))->assertOk();
                $paged = [...$paged, ...$page->json('data.*.id')];
                $cursor = $page->json('meta.next_cursor');
            } while ($cursor !== null && count($paged) < 50);
            expect($paged)->toBe($all)->and(count($paged))->toBeGreaterThan(2);
        }
        paAs($this->admin)->getJson('/v1/admin/workspaces?cursor=bm9wZQ')->assertStatus(400);
    });

    it('finds them on their own shard (ADR 0015)', function (): void {
        useSecondShard();
        $before = config('shards.placement');
        try {
            config(['shards.placement' => 2]);
            $other = ownerWithWorkspace('On Shard Two');
            hqSubscription($other['workspace'], 'active');
            expect(Catalog::table('workspaces')->where('id', $other['workspace'])->value('shard'))->toBe(2)
                ->and(paAs($this->admin)->getJson('/v1/admin/workspaces?state=active')->json('data.*.id'))->toContain($other['workspace']);
        } finally {
            config(['shards.placement' => $before]);
            app(TenantContext::class)->forget();
            if (! secondShardIsConfigured()) { // its rows are committed there: remove them
                DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
            }
            leaveSecondShard();
        }
    });
});

describe('workspace tabs (H26 to H29)', function (): void {
    it('lists members with their last activity and the open invitations, never a token', function (): void {
        inWs($this->ws, fn () => Catalog::table('workspaces_invitations')->insert([
            'id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'email' => 'sara@laila.example', 'role' => 'agent',
            'token_hash' => hash('sha256', 'secret-invite-token'), 'invited_by' => $this->seller['user']->id,
            'expires_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->seller['user']->tokens()->update(['last_used_at' => now()->subMinutes(4)]);

        $d = paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}")->assertOk();
        expect($d->json('data.members.0.last_active_at'))->not->toBeNull()
            ->and($d->json('data.invitations'))->toHaveCount(1)
            ->and($d->json('data.invitations.0'))->toMatchArray(['email' => 'sara@laila.example', 'role' => 'agent', 'invited_by' => $this->seller['user']->name])
            ->and($d->getContent())->not->toContain(hash('sha256', 'secret-invite-token'));
    });

    it('merges staff and team actions in one audit list, filtered, never another workspace\'s or a full IP', function (): void {
        $other = ownerWithWorkspace('Nile Shoes');
        app(AuditLog::class)->workspace($this->ws, 'team.member_invited', $this->seller['user']->id, data: ['role' => 'agent']);
        app(AuditLog::class)->workspace($other['workspace'], 'team.member_invited', $other['user']->id);
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/features/commerce", ['enabled' => true, 'reason' => 'deposit pilot'])->assertOk();
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$other['workspace']}/features/commerce", ['enabled' => true, 'reason' => 'other pilot'])->assertOk();

        $all = paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/audit")->assertOk();
        $actions = $all->json('data.*.action');
        expect($actions)->toContain('flags.changed')->toContain('team.member_invited')
            ->and(collect($all->json('data'))->firstWhere('action', 'flags.changed'))->toMatchArray(['source' => 'staff', 'reason' => 'deposit pilot'])
            ->and(collect($all->json('data'))->firstWhere('action', 'team.member_invited'))->toMatchArray(['source' => 'team', 'actor' => $this->seller['user']->name, 'actor_role' => 'owner'])
            ->and($all->getContent())->not->toContain('other pilot')->not->toContain('127.0.0.1')->not->toContain('user_agent');

        expect(paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/audit?who=staff")->json('data.*.source'))->each->toBe('staff')
            ->and(paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/audit?who=team")->json('data.*.source'))->each->toBe('team')
            ->and(paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/audit?action=flags.changed")->json('data.*.action'))->toBe(['flags.changed']);
        // page by page through both logs: every event once, in the same order
        $paged = [];
        $cursor = null;
        do {
            $page = paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/audit?per_page=1".($cursor !== null ? '&cursor='.urlencode($cursor) : ''))->assertOk();
            $paged = [...$paged, ...$page->json('data.*.id')];
            $cursor = $page->json('meta.next_cursor');
        } while ($cursor !== null && count($paged) < 50);
        expect($paged)->toBe($all->json('data.*.id'))->and(count($paged))->toBeGreaterThan(1);
        paAs($this->admin)->getJson('/v1/admin/workspaces/'.Str::uuid().'/audit')->assertNotFound();
    });

    it('groups the timeline and filters by group', function (): void {
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/features/commerce", ['enabled' => true, 'reason' => 'pilot'])->assertOk();
        $all = paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/timeline")->assertOk()->json('data');
        expect(collect($all)->firstWhere('kind', 'workspace.created')['group'])->toBe('setup')
            ->and(collect($all)->firstWhere('kind', 'staff.flags.changed')['group'])->toBe('staff');
        expect(paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/timeline?group=staff")->json('data.*.group'))->each->toBe('staff');
        paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/timeline?group=nope")->assertUnprocessable();
    });

    it('shows the support access history: grants and how they ended, and requests', function (): void {
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->postJson("/v1/admin/workspaces/{$this->ws}/support-access/request", ['mode' => 'act', 'duration' => '1h', 'reason' => 'ticket 2291'])->assertCreated();
        app('auth')->forgetGuards();
        test()->flushHeaders()->withHeaders([...$this->seller['headers'], 'Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/v1/workspace/support-access', ['mode' => 'view', 'duration' => '1h'])->assertCreated();
        app('auth')->forgetGuards();
        test()->flushHeaders()->withHeaders($this->seller['headers'])->deleteJson('/v1/workspace/support-access')->assertOk();

        $h = paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/support-access")->assertOk()->json('data');
        expect($h['active'])->toBeNull()
            ->and($h['grants'])->toHaveCount(1)
            ->and($h['grants'][0])->toMatchArray(['mode' => 'view', 'ended' => 'revoked', 'ended_by' => $this->seller['user']->name])
            ->and($h['requests'])->toHaveCount(1)
            ->and($h['requests'][0])->toMatchArray(['mode' => 'act', 'duration' => '1h', 'state' => 'open'])
            ->and(json_encode($h))->not->toContain('token');
        paAs($this->admin)->getJson('/v1/admin/workspaces/'.Str::uuid().'/support-access')->assertNotFound();
    });
});

describe('users (H6, H7)', function (): void {
    it('filters by unverified, no two-step, locked or suspended, and staff', function (): void {
        $unverified = User::factory()->create(['email_verified_at' => null]);
        $locked = User::factory()->create();
        $locked->forceFill(['sign_in_locked_until' => now()->addMinutes(30)])->save();
        $suspended = User::factory()->create();
        $suspended->forceFill(['suspended_at' => now(), 'suspended_reason' => 'fraud'])->save();

        $ids = fn (string $filter): array => paAs($this->admin)->getJson("/v1/admin/users?filter={$filter}&per_page=100")->assertOk()->json('data.*.id');
        expect($ids('unverified'))->toContain($unverified->id)->not->toContain($this->staffUser['user']->id)
            ->and($ids('no_two_factor'))->toContain($unverified->id)->not->toContain($this->staffUser['user']->id)
            ->and($ids('locked'))->toContain($locked->id)->toContain($suspended->id)->not->toContain($unverified->id)
            ->and($ids('staff'))->toBe([$this->staffUser['user']->id]);
        $row = collect(paAs($this->admin)->getJson('/v1/admin/users?filter=locked&per_page=100')->json('data'))->firstWhere('id', $locked->id);
        expect($row)->toMatchArray(['locked' => true])->and($row['locked_until'])->not->toBeNull();
        expect(collect(paAs($this->admin)->getJson('/v1/admin/users?filter=staff')->json('data'))->first()['staff_role'])->toBe('admin');
        paAs($this->admin)->getJson('/v1/admin/users?filter=everyone')->assertUnprocessable();
    });

    it('mirrors the sign-in lock when it starts, and staff unlock it with a reason and a fresh code', function (): void {
        $user = User::factory()->create(['email' => 'hana@laila.example']);
        $key = AccountAdministration::signInLockKey('hana@laila.example');
        RateLimiter::increment($key, 3600, 19);
        app('auth')->forgetGuards();
        test()->flushHeaders()->postJson('/v1/auth/login', ['email' => 'hana@laila.example', 'password' => 'wrong-password', 'device_name' => 'p'])->assertUnprocessable();
        expect($user->refresh()->sign_in_locked_until)->not->toBeNull()
            ->and(paAs($this->admin)->getJson("/v1/admin/users/{$user->id}")->json('data.sign_in'))->toMatchArray(['locked' => true]);

        paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/unlock", [])->assertUnprocessable(); // a reason
        paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/unlock", ['reason' => 'ticket 2289'])->assertOk()
            ->assertJsonPath('result.was_locked', true)->assertJsonPath('data.sign_in.locked', false);
        expect($user->refresh()->sign_in_locked_until)->toBeNull()
            ->and(RateLimiter::attempts($key))->toBe(0)
            ->and(Catalog::table('platform_audit_events')->where('action', 'user.unlocked')->where('target_id', $user->id)->value('reason'))->toBe('ticket 2289');

        // a fresh code, the permission, and never your own account
        $this->travel(11)->minutes();
        paAs($this->admin)->postJson("/v1/admin/users/{$user->id}/unlock", ['reason' => 'again'])->assertStatus(401)->assertJsonPath('code', 'step-up-required');
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->postJson("/v1/admin/users/{$user->id}/unlock", ['reason' => 'ticket'])->assertForbidden();
        $admin = paSignIn($this->staffUser);
        paAs($admin)->postJson("/v1/admin/users/{$this->staffUser['user']->id}/unlock", ['reason' => 'my own account'])->assertStatus(409)->assertJsonPath('code', 'own-account');
    });

    it('never puts the lock column in the seller\'s own account', function (): void {
        $this->seller['user']->forceFill(['sign_in_locked_until' => now()->addHour()])->save();
        app('auth')->forgetGuards();
        expect(test()->flushHeaders()->withHeaders($this->seller['headers'])->getJson('/v1/auth/me')->getContent())->not->toContain('sign_in_locked_until');
    });
});

describe('audit (H19)', function (): void {
    it('filters by step-up, actions only and a window, and exports CSV that is itself audited', function (): void {
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/features/commerce", ['enabled' => true, 'reason' => '=HYPERLINK("x")'])->assertOk();
        paAs($this->admin)->getJson('/v1/admin/overview')->assertOk();

        $stepUp = paAs($this->admin)->getJson('/v1/admin/audit?step_up=1&per_page=100')->assertOk()->json('data');
        expect(collect($stepUp)->pluck('action'))->toContain('flags.changed')->not->toContain('overview')
            ->and(collect($stepUp)->pluck('step_up')->unique()->all())->toBe([true]);
        expect(paAs($this->admin)->getJson('/v1/admin/audit?actions_only=1&per_page=100')->json('data.*.action'))->not->toContain('request');
        expect(paAs($this->admin)->getJson('/v1/admin/audit?from='.urlencode(now()->addMinute()->toIso8601String()))->json('data'))->toBe([]);

        $csv = paAs($this->admin)->get('/v1/admin/audit/export?actions_only=1')->assertOk();
        $body = $csv->streamedContent();
        expect($csv->headers->get('Content-Type'))->toContain('text/csv')
            ->and($body)->toContain('flags.changed')->toContain("'=HYPERLINK")->not->toContain('127.0.0.1')->not->toContain('user_agent')
            ->and(Catalog::table('platform_audit_events')->where('action', 'audit.exported')->count())->toBe(1);

        paAs($this->admin)->get('/v1/admin/audit/export?from='.urlencode(now()->subDays(100)->toIso8601String()))->assertUnprocessable();
        // a formula after leading blanks is still a formula to a spreadsheet
        app(PlatformAudit::class)->record('note.test', 'probe@trik.example', reason: "\u{00A0} =1+1");
        expect(paAs($this->admin)->get('/v1/admin/audit/export?action=note.test')->streamedContent())->toContain("'\u{00A0} =1+1");

        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->get('/v1/admin/audit/export')->assertForbidden();
        $this->travel(11)->minutes();
        paAs($this->admin)->get('/v1/admin/audit/export')->assertStatus(401);
    });

    it('reads a window with an offset as that moment, and exports the 30 days before `to` when only `to` is given', function (): void {
        foreach (['window.before' => now()->subMinutes(90), 'window.inside' => now()->subMinutes(30), 'window.old' => now()->subDays(50)] as $action => $at) {
            $this->travelTo($at, fn () => app(PlatformAudit::class)->record($action, 'probe@trik.example'));
        }
        $from = urlencode(now()->subHour()->setTimezone('+02:00')->toIso8601String()); // an hour ago, written with an offset
        expect(paAs($this->admin)->getJson("/v1/admin/audit?actions_only=1&per_page=100&from={$from}")->assertOk()->json('data.*.action'))
            ->toContain('window.inside')->not->toContain('window.before');

        $to = urlencode(now()->subDays(40)->toIso8601String());
        expect(paAs($this->admin)->get("/v1/admin/audit/export?to={$to}")->assertOk()->streamedContent())
            ->toContain('window.old')->not->toContain('window.inside');
    });
});

describe('deletions (H10)', function (): void {
    it('counts what a deletion removes while the request is open', function (): void {
        $d = paAs($this->admin)->postJson("/v1/admin/workspaces/{$this->ws}/deletion", ['reason' => 'owner asked', 'confirm_name' => 'Laila Fashion'])->assertCreated()->json('data');
        $impact = paAs($this->admin)->getJson("/v1/admin/deletions/{$d['id']}/impact")->assertOk()->json('data');
        expect($impact)->toMatchArray(['members' => 1, 'conversations' => 0, 'orders' => 0, 'contacts' => 0, 'open_invoices' => 0]);

        paAs($this->admin)->postJson("/v1/admin/deletions/{$d['id']}/cancel", ['reason' => 'changed mind'])->assertOk();
        paAs($this->admin)->getJson("/v1/admin/deletions/{$d['id']}/impact")->assertStatus(409)->assertJsonPath('code', 'deletion-closed');
        paAs($this->admin)->getJson('/v1/admin/deletions/'.Str::uuid().'/impact')->assertNotFound();
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->getJson("/v1/admin/deletions/{$d['id']}/impact")->assertForbidden();
    });
});

describe('staff (H18)', function (): void {
    it('reads the role map from the code, and shows two-step sign-in and last activity', function (): void {
        $map = paAs($this->admin)->getJson('/v1/admin/staff/roles')->assertOk()->json('data');
        $by = collect($map['permissions'])->keyBy('key');
        expect($map['roles'])->toBe(['owner', 'admin', 'support', 'engineer', 'finance'])
            ->and($by)->toHaveCount(count(PlatformRole::PERMISSIONS))
            ->and($by['platform.plans.manage']['roles'])->toBe(['owner' => true, 'admin' => false, 'support' => false, 'engineer' => false, 'finance' => false])
            ->and($by['platform.desk.reply']['roles']['support'])->toBeTrue()
            ->and($by['platform.billing.manage']['roles']['finance'])->toBeTrue();

        $staff = paAs($this->admin)->getJson('/v1/admin/staff')->assertOk()->json('data.0');
        expect($staff)->toMatchArray(['role' => 'admin', 'two_factor' => true])->and($staff['last_active_at'])->not->toBeNull();
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->getJson('/v1/admin/staff/roles')->assertForbidden();
    });
});

describe('health (H11)', function (): void {
    it('lists each connected number\'s provider state, lab numbers left out, and never a message', function (): void {
        $number = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-H', ['api_key' => 'secret-api-key']));
        inWs($this->ws, fn () => DB::table('whatsapp_numbers')->where('id', $number->id)->update(['quality_rating' => 'RED', 'messaging_tier' => 'TIER_1K', 'health_checked_at' => now()]));
        deliver($number, customerWrites(text: 'عنواني ١٢ شارع التحرير', pnid: 'PNID-H'));

        $res = paAs($this->admin)->getJson('/v1/admin/health')->assertOk();
        $numbers = $res->json('data.numbers');
        expect($numbers['totals']['red'])->toBeGreaterThanOrEqual(1)
            ->and(collect($numbers['items'])->firstWhere('number_id', $number->id))->toMatchArray(['quality' => 'red', 'messaging_tier' => 'TIER_1K', 'workspace_name' => 'Laila Fashion'])
            ->and($res->getContent())->not->toContain('التحرير')->not->toContain('secret-api-key');
    });
});

describe('status page history (C9 to C11)', function (): void {
    it('publishes every incident of 12 months with both titles and the duration, filtered by kind', function (): void {
        $inc = paAs($this->admin)->postJson('/v1/admin/status/incidents', [
            'kind' => 'incident', 'status' => 'investigating', 'impact' => 'minor', 'components' => ['whatsapp_sending'],
            'title_ar' => 'بعض الرسائل متأخرة', 'title_en' => 'Some messages are delayed', 'body_ar' => 'بنشوف المشكلة', 'body_en' => 'We are looking into it',
        ])->assertCreated()->json('data');
        $this->travel(30)->minutes();
        $again = paSignIn($this->staffUser); // 30 idle minutes end a session
        paAs($again)->postJson("/v1/admin/status/incidents/{$inc['id']}/updates", ['status' => 'resolved', 'body_ar' => 'اتحلت', 'body_en' => 'Fixed'])->assertOk();

        app('auth')->forgetGuards();
        $list = test()->flushHeaders()->getJson('/v1/status/incidents')->assertOk();
        expect($list->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=60');
        expect($list->json('data.0'))->toMatchArray(['title' => ['ar' => 'بعض الرسائل متأخرة', 'en' => 'Some messages are delayed'], 'ongoing' => false])
            ->and($list->json('data.0.duration_seconds'))->toBeGreaterThanOrEqual(1790)->toBeLessThanOrEqual(1810)
            ->and($list->getContent())->not->toContain($this->staffUser['user']->email);
        expect(test()->flushHeaders()->getJson('/v1/status/incidents?kind=maintenance')->json('data'))->toBe([]);
        test()->flushHeaders()->getJson("/v1/status/incidents/{$inc['id']}")->assertOk()->assertJsonPath('data.updates.0.status', 'resolved');
        test()->flushHeaders()->getJson('/v1/status/incidents/'.Str::uuid())->assertNotFound();
        test()->flushHeaders()->getJson('/v1/status/incidents/not-a-uuid')->assertNotFound();
        expect(paAs($again)->getJson('/v1/admin/status/incidents?kind=maintenance')->json('data'))->toBe([])
            ->and(paAs($again)->getJson('/v1/admin/status/incidents?kind=incident')->json('data.0.duration_seconds'))->toBeGreaterThanOrEqual(1790);
    });

    it('counts no time for maintenance closed before its planned start', function (): void {
        $m = paAs($this->admin)->postJson('/v1/admin/status/incidents', [
            'kind' => 'maintenance', 'status' => 'scheduled', 'impact' => 'minor', 'components' => ['api'],
            'title_ar' => 'صيانة مخططة', 'title_en' => 'Planned maintenance', 'body_ar' => 'تحديث قاعدة البيانات', 'body_en' => 'A database upgrade',
            'scheduled_start' => now()->addMinutes(20)->toIso8601String(), 'scheduled_end' => now()->addMinutes(50)->toIso8601String(),
        ])->assertCreated()->json('data');
        expect($m)->toMatchArray(['duration_seconds' => null, 'ongoing' => false]);
        paAs($this->admin)->postJson("/v1/admin/status/incidents/{$m['id']}/updates", ['status' => 'completed', 'body_ar' => 'اتلغت', 'body_en' => 'Cancelled'])->assertOk();
        $this->travel(25)->minutes();
        app('auth')->forgetGuards();
        test()->flushHeaders()->getJson("/v1/status/incidents/{$m['id']}")->assertOk()->assertJsonPath('data.duration_seconds', 0)->assertJsonPath('data.ongoing', false);
    });
});

it('takes true and false on the yes/no filters HQ sends', function (string $path): void {
    foreach (['true', 'false', '1', '0'] as $value) {
        paAs($this->admin)->getJson("/v1/admin/{$path}={$value}")->assertOk();
    }
})->with(['workspaces?include_lab', 'workspaces?needs_look', 'audit?step_up', 'audit?actions_only']);

it('reads false as no: lab workspaces stay out', function (): void {
    Catalog::table('workspaces')->where('id', $this->ws)->update(['sandbox' => true]);
    expect(paAs($this->admin)->getJson('/v1/admin/workspaces?include_lab=false')->json('data'))->toBe([])
        ->and(paAs($this->admin)->getJson('/v1/admin/workspaces?include_lab=true')->json('data.0.id'))->toBe($this->ws);
});
