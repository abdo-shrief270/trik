<?php

declare(strict_types=1);

use App\Support\Http\Problem;
use App\Support\Limits\AccountLimits;
use App\Support\Limits\Limit;
use App\Support\Limits\LimitScope;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Platform\Application\LimitOverrides;
use Modules\Platform\Application\PlatformAccountLimits;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Domain\PlatformRole;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;

require_once __DIR__.'/../PlatformHelpers.php';

/* Per-account limit overrides in Trik HQ (#424). */

beforeEach(function (): void {
    Notification::fake();
    config([
        'trik.limits.max_workspaces_per_organization' => ['default' => 10, 'ceiling' => 50],
        'trik.limits.max_open_invitations' => ['default' => 100, 'ceiling' => 500],
        'trik.limits.broadcast_daily_cap' => ['default' => 10000, 'ceiling' => 100000],
    ]);
    $this->staff = paUser(PlatformRole::Admin);
    $this->admin = paSignIn($this->staff);
    $this->seller = ownerWithWorkspace('Laila Store');
    $this->ws = $this->seller['workspace'];
    $this->org = (string) Catalog::table('workspaces')->where('id', $this->ws)->value('organization_id');
});

function limitsInvite(array $seller, string $email): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders($seller['headers'] + ['Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/v1/workspace/invitations', ['email' => $email, 'role' => 'agent']);
}

/** @return list<PhoneNumber> */
function limitsRecipients(int $count, int $from = 0): array
{
    return array_map(fn (int $i): PhoneNumber => PhoneNumber::fromString('0101'.str_pad((string) $i, 7, '0', STR_PAD_LEFT)), range($from + 1, $from + $count));
}

function limitsBroadcast(string $ws, WhatsAppNumber $number, array $recipients): int
{
    return app(TenantContext::class)->run($ws, fn (): int => app(SendBroadcast::class)->handle($number, (string) Str::uuid(), new TemplateMessage('summer_sale', 'ar'), $recipients));
}

describe('reading and setting', function (): void {
    it('lists the scope\'s limits with defaults and ceilings', function (): void {
        paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/limits")->assertOk()
            ->assertJsonPath('data', [
                ['key' => 'max_open_invitations', 'scope' => 'workspace', 'value' => 100, 'default' => 100, 'ceiling' => 500, 'source' => 'default', 'plan' => null, 'overridden_by' => null, 'reason' => null, 'updated_at' => null],
                ['key' => 'broadcast_daily_cap', 'scope' => 'workspace', 'value' => 10000, 'default' => 10000, 'ceiling' => 100000, 'source' => 'default', 'plan' => null, 'overridden_by' => null, 'reason' => null, 'updated_at' => null],
            ]);
        paAs($this->admin)->getJson("/v1/admin/organizations/{$this->org}/limits")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.key', 'max_workspaces_per_organization')->assertJsonPath('data.0.scope', 'organization');
    });

    it('applies a workspace override at once, then goes back to the default', function (): void {
        limitsInvite($this->seller, 'one@example.com')->assertCreated();

        $res = paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/limits/max_open_invitations", ['value' => 1, 'reason' => 'abuse report #7'])->assertOk();
        $row = collect($res->json('data'))->firstWhere('key', 'max_open_invitations');
        expect($row)->toMatchArray(['value' => 1, 'default' => 100, 'source' => 'override', 'reason' => 'abuse report #7',
            'overridden_by' => ['id' => $this->staff['user']->id, 'email' => $this->staff['user']->email]])
            ->and($row['updated_at'])->toBeString();

        // no waiting for a cache to expire; the message says the effective number
        limitsInvite($this->seller, 'two@example.com')->assertForbidden()->assertJsonPath('code', 'invitation-limit')
            ->assertJsonPath('detail', fn (string $d): bool => str_contains($d, 'at most 1 open'));

        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/limits/max_open_invitations", ['value' => null, 'reason' => 'resolved'])->assertOk()
            ->assertJsonPath('data.0.source', 'default')->assertJsonPath('data.0.value', 100)->assertJsonPath('data.0.overridden_by', null);
        limitsInvite($this->seller, 'two@example.com')->assertCreated();
        expect(Catalog::table('platform_limit_overrides')->count())->toBe(0);
    });

    it('applies an organization override to creating workspaces; lowering below usage removes nothing', function (): void {
        app('auth')->forgetGuards();
        $this->flushHeaders()->withHeaders($this->seller['headers'])->postJson('/v1/workspaces', ['name' => 'Second'])->assertCreated();

        paAs($this->admin)->putJson("/v1/admin/organizations/{$this->org}/limits/max_workspaces_per_organization", ['value' => 1, 'reason' => 'trial account'])
            ->assertOk()->assertJsonPath('data.0.value', 1);
        app('auth')->forgetGuards();
        $this->flushHeaders()->withHeaders($this->seller['headers'])->postJson('/v1/workspaces', ['name' => 'Third'])
            ->assertForbidden()->assertJsonPath('code', 'workspace-limit')->assertJsonPath('detail', fn (string $d): bool => str_contains($d, 'at most 1 '));
        expect(Catalog::table('workspaces')->where('organization_id', $this->org)->count())->toBe(2); // both stay

        paAs($this->admin)->putJson("/v1/admin/organizations/{$this->org}/limits/max_workspaces_per_organization", ['value' => 3, 'reason' => 'paid plan'])->assertOk();
        app('auth')->forgetGuards();
        $this->flushHeaders()->withHeaders($this->seller['headers'])->postJson('/v1/workspaces', ['name' => 'Third'])->assertCreated();
    });

    it('writes exactly one audit row per change, in the same transaction, and emails nobody', function (): void {
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/limits/broadcast_daily_cap", ['value' => 500, 'reason' => 'new number warming up'])->assertOk();
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/limits/broadcast_daily_cap", ['value' => null, 'reason' => 'warmed up'])->assertOk();

        $audit = Catalog::table('platform_audit_events')->where('action', 'limit.changed')->orderBy('at')->orderBy('id')->get();
        expect($audit)->toHaveCount(2)
            ->and($audit[0]->target_type)->toBe('workspace')->and($audit[0]->target_id)->toBe($this->ws)
            ->and($audit[0]->workspace_id)->toBe($this->ws)->and($audit[0]->reason)->toBe('new number warming up')
            ->and(json_decode($audit[0]->data, true))->toEqual(['key' => 'broadcast_daily_cap', 'before' => 10000, 'after' => 500, 'override_before' => null, 'override' => 500, 'ceiling' => 100000, 'above_ceiling' => false])
            ->and(json_decode($audit[1]->data, true))->toEqual(['key' => 'broadcast_daily_cap', 'before' => 500, 'after' => 10000, 'override_before' => 500, 'override' => null, 'ceiling' => 100000, 'above_ceiling' => false]);

        paAs($this->admin)->putJson("/v1/admin/organizations/{$this->org}/limits/max_workspaces_per_organization", ['value' => 2, 'reason' => 'trial'])->assertOk();
        $row = Catalog::table('platform_audit_events')->where('action', 'limit.changed')->where('target_type', 'organization')->sole();
        expect($row->organization_id)->toBe($this->org)->and($row->workspace_id)->toBeNull();

        Notification::assertNothingSent();
    });

    it('refuses the change, and keeps nothing, when the cache can\'t be cleared', function (): void {
        // with Redis down a change can't be seen by every worker: better a 5xx than a value the cache contradicts
        Cache::shouldReceive('add')->andThrow(new RedisException('Connection refused'));
        Cache::shouldReceive('increment')->andThrow(new RedisException('Connection refused'));

        expect(fn () => app(LimitOverrides::class)->set(Limit::BroadcastDailyCap, $this->ws, 5, 'abuse', false))->toThrow(RedisException::class);
        expect(Catalog::table('platform_limit_overrides')->count())->toBe(0)
            ->and(Catalog::table('platform_audit_events')->where('action', 'limit.changed')->count())->toBe(0);
    });
});

describe('the cache', function (): void {
    it('is cleared by every change: a read right after a PUT sees the new value', function (): void {
        // the entry readers use now: under the subject's current generation
        $current = fn (): string => PlatformAccountLimits::cacheKey(LimitScope::Workspace, $this->ws, (int) Cache::get(PlatformAccountLimits::generationKey(LimitScope::Workspace, $this->ws)));
        $limits = app(AccountLimits::class);
        expect($limits->value(Limit::MaxOpenInvitations, $this->ws))->toBe(100)
            ->and(Cache::get($current()))->toBe([]);
        $before = $current();

        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/limits/max_open_invitations", ['value' => 7, 'reason' => 'abuse'])->assertOk();
        expect($current())->not->toBe($before)
            ->and(Cache::has($current()))->toBeFalse()
            ->and($limits->value(Limit::MaxOpenInvitations, $this->ws))->toBe(7)
            ->and(Cache::get($current()))->toBe(['max_open_invitations' => 7]);

        // a direct write isn't seen while cached: the HQ write path is what invalidates it
        Catalog::table('platform_limit_overrides')->where('workspace_id', $this->ws)->update(['value' => 9]);
        expect($limits->value(Limit::MaxOpenInvitations, $this->ws))->toBe(7);
        PlatformAccountLimits::invalidate(LimitScope::Workspace, $this->ws);
        expect($limits->value(Limit::MaxOpenInvitations, $this->ws))->toBe(9);
    });

    it('a read that loads before a change commits must not refill the cache with the old value', function (): void {
        $staff = paUser(PlatformRole::Admin);
        app(StaffContext::class)->set((string) $staff['user']->id, PlatformRole::Admin, (string) $staff['user']->email, 1);
        $fired = false;
        // the change lands while the read is between its catalog query and its cache write
        DB::listen(function (QueryExecuted $q) use (&$fired): void {
            if (! $fired && str_contains($q->sql, 'from "platform_limit_overrides"') && ! str_contains($q->sql, 'for update')) {
                $fired = true;
                app(LimitOverrides::class)->set(Limit::MaxOpenInvitations, $this->ws, 1, 'abuse', false);
            }
        });

        expect(app(AccountLimits::class)->value(Limit::MaxOpenInvitations, $this->ws))->toBe(100) // in flight: the old value
            ->and($fired)->toBeTrue()
            ->and(app(AccountLimits::class)->value(Limit::MaxOpenInvitations, $this->ws))->toBe(1);
    });

    it('restarts a lost generation at random, never where an earlier run of generations left entries', function (): void {
        $limits = app(AccountLimits::class);
        expect($limits->value(Limit::MaxOpenInvitations, $this->ws))->toBe(100);
        $genKey = PlatformAccountLimits::generationKey(LimitScope::Workspace, $this->ws);
        $first = (int) Cache::get($genKey);

        app(LimitOverrides::class)->set(Limit::MaxOpenInvitations, $this->ws, 4, 'abuse', false);
        expect($limits->value(Limit::MaxOpenInvitations, $this->ws))->toBe(4);
        Cache::forget($genKey); // expired or evicted
        Catalog::table('platform_limit_overrides')->where('workspace_id', $this->ws)->update(['value' => 5]);

        expect($limits->value(Limit::MaxOpenInvitations, $this->ws))->toBe(5)
            ->and((int) Cache::get($genKey))->not->toBe($first)->not->toBe($first + 2);
    });

    it('reads the catalog when Redis is down, never the config default', function (): void {
        Exceptions::fake();
        Catalog::table('platform_limit_overrides')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'key' => 'broadcast_daily_cap', 'value' => 3, 'reason' => 'abuse']);
        Cache::shouldReceive('get')->andThrow(new RedisException('Connection refused'));

        expect(app(AccountLimits::class)->value(Limit::BroadcastDailyCap, $this->ws))->toBe(3)
            ->and(app(AccountLimits::class)->value(Limit::MaxOpenInvitations, $this->ws))->toBe(100);
        Exceptions::assertReported(RedisException::class);
    });

    it('still answers when the cache can be read but not written', function (): void {
        Exceptions::fake();
        Cache::shouldReceive('get')->andReturn(null);
        Cache::shouldReceive('add')->andReturn(true);
        Cache::shouldReceive('put')->andThrow(new RedisException('READONLY'));

        expect(app(AccountLimits::class)->value(Limit::BroadcastDailyCap, $this->ws))->toBe(10000);
        Exceptions::assertReported(RedisException::class);
    });

    it('is a new instance per resolution (Octane: no state between requests)', function (): void {
        expect(app(AccountLimits::class))->toBeInstanceOf(PlatformAccountLimits::class)
            ->and(app(AccountLimits::class))->not->toBe(app(AccountLimits::class));
    });
});

describe('who may change what', function (): void {
    it('needs staff, the permission, a fresh code, a known key of the right scope and valid input', function (): void {
        $url = "/v1/admin/workspaces/{$this->ws}/limits/max_open_invitations";
        $body = ['value' => 5, 'reason' => 'abuse report'];

        // not staff: 404 (a seller's token, a signed-out caller)
        app('auth')->forgetGuards();
        $this->flushHeaders()->withHeaders($this->seller['headers'])->putJson($url, $body)->assertNotFound();
        $this->flushHeaders()->withHeaders($this->seller['headers'])->getJson("/v1/admin/workspaces/{$this->ws}/limits")->assertNotFound();
        app('auth')->forgetGuards();
        $this->flushHeaders()->putJson($url, $body)->assertNotFound();

        // support may look, not change
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->getJson("/v1/admin/workspaces/{$this->ws}/limits")->assertOk();
        paAs($support)->getJson("/v1/admin/organizations/{$this->org}/limits")->assertOk();
        paAs($support)->putJson($url, $body)->assertForbidden();
        paAs($support)->putJson("/v1/admin/organizations/{$this->org}/limits/max_workspaces_per_organization", $body)->assertForbidden();
        $finance = paSignIn(paUser(PlatformRole::Finance));
        paAs($finance)->putJson($url, $body)->assertForbidden();

        // unknown subject, unknown key, a key of the other scope, a key the route refuses
        paAs($this->admin)->putJson('/v1/admin/workspaces/'.Str::uuid().'/limits/max_open_invitations', $body)->assertNotFound();
        paAs($this->admin)->getJson('/v1/admin/organizations/'.Str::uuid().'/limits')->assertNotFound();
        paAs($this->admin)->getJson("/v1/admin/organizations/{$this->ws}/limits")->assertNotFound(); // a workspace id isn't an organization
        paAs($this->admin)->getJson('/v1/admin/workspaces/not-a-uuid/limits')->assertNotFound();
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/limits/teleports", $body)->assertNotFound()->assertJsonPath('code', 'unknown-limit-key');
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/limits/max_workspaces_per_organization", $body)->assertNotFound()->assertJsonPath('code', 'unknown-limit-key');
        paAs($this->admin)->putJson("/v1/admin/organizations/{$this->org}/limits/broadcast_daily_cap", $body)->assertNotFound()->assertJsonPath('code', 'unknown-limit-key');
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/limits/MAX-1", $body)->assertNotFound();

        // validation: both fields, an integer in 0..1,000,000 (strictly), a reason of 3..500
        foreach ([
            ['reason' => 'abuse report'],
            ['value' => 5],
            ['value' => 5, 'reason' => 'no'],
            ['value' => 5, 'reason' => str_repeat('x', 501)],
            ['value' => -1, 'reason' => 'abuse report'],
            ['value' => 1_000_001, 'reason' => 'abuse report'],
            ['value' => '12', 'reason' => 'abuse report'],
            ['value' => 1.5, 'reason' => 'abuse report'],
            ['value' => true, 'reason' => 'abuse report'],
            ['value' => [5], 'reason' => 'abuse report'],
        ] as $invalid) {
            paAs($this->admin)->putJson($url, $invalid)->assertUnprocessable();
        }
        expect(Catalog::table('platform_limit_overrides')->count())->toBe(0);

        // forged fields are ignored: the subject and the key come from the path, the author from the session
        paAs($this->admin)->putJson($url, [...$body, 'workspace_id' => (string) Str::uuid(), 'key' => 'broadcast_daily_cap', 'updated_by' => (string) Str::uuid(), 'scope' => 'organization'])->assertOk();
        $row = Catalog::table('platform_limit_overrides')->sole();
        expect($row->workspace_id)->toBe($this->ws)->and($row->key)->toBe('max_open_invitations')->and($row->updated_by)->toBe($this->staff['user']->id)->and($row->organization_id)->toBeNull();

        // 0 is allowed (off), and so is the absolute maximum for the owner
        paAs($this->admin)->putJson($url, ['value' => 0, 'reason' => 'invitations off'])->assertOk()->assertJsonPath('data.0.value', 0);
        limitsInvite($this->seller, 'blocked@example.com')->assertForbidden()->assertJsonPath('code', 'invitation-limit');

        $this->travel(11)->minutes();
        paAs($this->admin)->putJson($url, $body)->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
        paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/limits")->assertOk(); // reading needs no fresh code
    });

    it('keeps values above the ceiling for the owner; anyone with the permission can lower', function (): void {
        $url = "/v1/admin/workspaces/{$this->ws}/limits/max_open_invitations";
        paAs($this->admin)->putJson($url, ['value' => 500, 'reason' => 'big team'])->assertOk(); // the ceiling itself is fine
        paAs($this->admin)->putJson($url, ['value' => 501, 'reason' => 'bigger team'])->assertForbidden()->assertJsonPath('code', 'limit-above-ceiling');
        expect(app(AccountLimits::class)->value(Limit::MaxOpenInvitations, $this->ws))->toBe(500);

        $owner = paSignIn(paUser(PlatformRole::Owner));
        paAs($owner)->putJson($url, ['value' => 1_000_000, 'reason' => 'enterprise contract'])->assertOk()->assertJsonPath('data.0.value', 1_000_000);
        $audit = Catalog::table('platform_audit_events')->where('action', 'limit.changed')->orderByDesc('at')->orderByDesc('id')->first();
        expect(json_decode((string) $audit?->data, true))->toMatchArray(['after' => 1_000_000, 'ceiling' => 500, 'above_ceiling' => true]);

        // an admin may lower it, even to a value still above the ceiling, but not raise it again
        paAs($this->admin)->putJson($url, ['value' => 800, 'reason' => 'contract changed'])->assertOk();
        paAs($this->admin)->putJson($url, ['value' => 900, 'reason' => 'contract changed'])->assertForbidden()->assertJsonPath('code', 'limit-above-ceiling');
        paAs($this->admin)->putJson($url, ['value' => null, 'reason' => 'contract ended'])->assertOk()->assertJsonPath('data.0.value', 100);

        // the organization scope follows the same rule
        paAs($this->admin)->putJson("/v1/admin/organizations/{$this->org}/limits/max_workspaces_per_organization", ['value' => 51, 'reason' => 'agency'])
            ->assertForbidden()->assertJsonPath('code', 'limit-above-ceiling');
    });

    it('gives platform.limits.above_ceiling to the owner only', function (): void {
        foreach (PlatformRole::cases() as $role) {
            $staff = paSignIn(paUser($role));
            $permissions = paAs($staff)->getJson('/v1/admin/me')->assertOk()->json('data.permissions');
            expect(in_array('platform.limits.above_ceiling', $permissions, true))->toBe($role === PlatformRole::Owner, $role->value);
        }
        expect(PlatformRole::PERMISSIONS)->toHaveKey('platform.limits.above_ceiling');
    });
});

describe('the open invitations limit', function (): void {
    it('counts open invitations under a per-workspace lock, so two at once can\'t both pass the limit', function (): void {
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });
        limitsInvite($this->seller, 'one@example.com')->assertCreated();

        $lock = collect($statements)->search(fn (string $s): bool => $s === 'select pg_advisory_xact_lock(hashtextextended(?, 0))');
        $count = collect($statements)->search(fn (string $s): bool => str_contains($s, 'count(*)') && str_contains($s, '"workspaces_invitations"'));
        $insert = collect($statements)->search(fn (string $s): bool => str_starts_with($s, 'insert into "workspaces_invitations"'));
        expect($lock)->toBeInt()->and($count)->toBeGreaterThan($lock)->and($insert)->toBeGreaterThan($count);
    });
});

describe('the broadcast daily cap', function (): void {
    beforeEach(function (): void {
        $this->number = app(TenantContext::class)->run($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-CAP', ['api_key' => 'k']));
    });

    it('refuses the whole broadcast that would pass the cap, and counts per day in the workspace\'s time zone', function (): void {
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/limits/broadcast_daily_cap", ['value' => 5, 'reason' => 'new number'])->assertOk();
        // 23:00 in Cairo (the workspace's default time zone) is 21:00 UTC: the UTC day still has 3 hours to go
        $this->travelTo(CarbonImmutable::parse('2027-01-10 23:00', 'Africa/Cairo'));

        expect(limitsBroadcast($this->ws, $this->number, limitsRecipients(3)))->toBe(3);
        // 3 + 3 > 5: nothing of it is queued, not even the 2 that would fit
        expect(fn () => limitsBroadcast($this->ws, $this->number, limitsRecipients(3, 10)))
            ->toThrow(fn (Problem $p) => expect($p->problemCode)->toBe('broadcast-daily-cap')->and($p->status)->toBe(403));
        // duplicates count once: 3 + 2 = 5 fits exactly
        expect(limitsBroadcast($this->ws, $this->number, [...limitsRecipients(2, 20), ...limitsRecipients(2, 20)]))->toBe(2);
        expect(fn () => limitsBroadcast($this->ws, $this->number, limitsRecipients(1, 30)))->toThrow(Problem::class);
        expect(app(TenantContext::class)->run($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->count()))->toBe(5);

        // midnight in Cairo starts from zero, while it is still 22:00 the same day in UTC
        $this->travel(1)->hours();
        expect(now()->utc()->format('Y-m-d H'))->toBe('2027-01-10 22');
        expect(limitsBroadcast($this->ws, $this->number, limitsRecipients(5, 40)))->toBe(5);
    });

    it('counts per workspace, and 0 turns broadcasts off', function (): void {
        $other = ownerWithWorkspace('Other Store');
        $otherNumber = app(TenantContext::class)->run($other['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-OTHER', ['api_key' => 'k']));
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws}/limits/broadcast_daily_cap", ['value' => 2, 'reason' => 'abuse'])->assertOk();

        expect(limitsBroadcast($this->ws, $this->number, limitsRecipients(2)))->toBe(2)
            ->and(limitsBroadcast($other['workspace'], $otherNumber, limitsRecipients(20)))->toBe(20); // the default, its own count

        paAs($this->admin)->putJson("/v1/admin/workspaces/{$other['workspace']}/limits/broadcast_daily_cap", ['value' => 0, 'reason' => 'spam'])->assertOk();
        expect(fn () => limitsBroadcast($other['workspace'], $otherNumber, limitsRecipients(1, 100)))->toThrow(Problem::class);
    });

    it('takes a per-workspace lock first, so concurrent broadcasts are counted one after the other', function (): void {
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });
        limitsBroadcast($this->ws, $this->number, limitsRecipients(1));

        $lock = array_search('select pg_advisory_xact_lock(hashtextextended(?, 0))', $statements, true);
        $count = collect($statements)->search(fn (string $s): bool => str_contains($s, 'count(*)') && str_contains($s, 'whatsapp_broadcast_sends'));
        $insert = collect($statements)->search(fn (string $s): bool => str_starts_with($s, 'insert into "whatsapp_broadcast_sends"'));
        expect($lock)->toBeInt()->and($count)->toBeGreaterThan($lock)->and($insert)->toBeGreaterThan($count);
    });
});

describe('on a second shard', function (): void {
    beforeEach(function (): void {
        $this->shard2 = useSecondShard();
        config(['shards.placement' => 2]);
        $owner = User::factory()->create();
        $org = app(CreateOrganization::class)->handle('Shard Two Org', $owner->id)->id;
        $this->ws2 = app(CreateWorkspace::class)->handle('Shard Two', $owner->id, $org)->id;
        $this->org2 = $org;
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it('keeps a shard-2 workspace\'s overrides in the catalog and enforces them on its shard', function (): void {
        expect(shardOf($this->ws2)->getName())->toBe('shard_2');
        paAs($this->admin)->putJson("/v1/admin/workspaces/{$this->ws2}/limits/broadcast_daily_cap", ['value' => 2, 'reason' => 'shard two'])->assertOk()
            ->assertJsonPath('data.1.value', 2);
        paAs($this->admin)->putJson("/v1/admin/organizations/{$this->org2}/limits/max_workspaces_per_organization", ['value' => 1, 'reason' => 'shard two'])->assertOk();
        expect(Catalog::table('platform_limit_overrides')->where('workspace_id', $this->ws2)->count())->toBe(1);

        $number = app(TenantContext::class)->run($this->ws2, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-S2', ['api_key' => 'k']));
        expect(limitsBroadcast($this->ws2, $number, limitsRecipients(2)))->toBe(2);
        expect(fn () => limitsBroadcast($this->ws2, $number, limitsRecipients(1, 10)))->toThrow(Problem::class);

        expect(fn () => app(CreateWorkspace::class)->handle('Second on shard two', User::factory()->create()->id, $this->org2))
            ->toThrow(Problem::class);
    });
});
