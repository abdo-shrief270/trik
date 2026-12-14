<?php

declare(strict_types=1);

use App\Support\Cache\Generational;
use App\Support\Features\Features;
use App\Support\Maintenance\Maintenance;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Modules\Platform\Application\AccountActions;
use Modules\Platform\Application\Announcements;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Application\WorkspaceFeatures;
use Modules\Platform\Domain\PlatformRole;
use Modules\Workspaces\Application\WorkspaceSuspensions;
use Tests\TestCase;

require_once __DIR__.'/../PlatformHelpers.php';

/*
 * Cached security state (#514): a workspace's suspension, its features and maintenance mode are cached in Redis under a
 * generation (App\Support\Cache\Generational). A read that loaded the database before a change committed must not put
 * the old value back in the cache: the next read sees the change, on every worker.
 */

beforeEach(function (): void {
    $this->staff = paUser(PlatformRole::Admin);
    $this->admin = paSignIn($this->staff);
    $this->seller = ownerWithWorkspace('Laila Store');
});

/** As the seller, in their workspace. */
function cachedStateSeller(array $seller): TestCase
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders($seller['headers']);
}

/** Runs $change once, the first time a query matching $match runs: between a cached read's database query and its cache write. */
function changeMidRead(callable $match, callable $change): Closure
{
    $fired = false;
    DB::listen(function (QueryExecuted $q) use (&$fired, $match, $change): void {
        if (! $fired && $match($q->sql)) {
            $fired = true;
            $change();
        }
    });

    return function () use (&$fired): bool {
        return $fired;
    };
}

function actAsStaff(array $staff): void
{
    app(StaffContext::class)->set((string) $staff['user']->id, PlatformRole::Admin, (string) $staff['user']->email, 1);
}

/** The query WorkspaceStatus::suspended() runs. */
function isSuspensionRead(string $sql): bool
{
    return str_contains($sql, 'from "workspaces"') && str_contains($sql, '"suspended_at" is not null');
}

describe('a workspace suspension', function (): void {
    it('a read in flight while staff suspend the workspace does not cache "active": the next read is suspended', function (): void {
        $ws = $this->seller['workspace'];
        $fired = changeMidRead(isSuspensionRead(...), fn () => app(WorkspaceSuspensions::class)->suspend($ws, 'Meta spam complaints'));

        expect(WorkspaceStatus::suspended($ws))->toBeFalse() // in flight: the old value
            ->and($fired())->toBeTrue()
            ->and(WorkspaceStatus::suspended($ws))->toBeTrue();
    });

    it('a read in flight while staff reactivate does not keep the workspace suspended', function (): void {
        $ws = $this->seller['workspace'];
        app(WorkspaceSuspensions::class)->suspend($ws, 'Meta spam complaints');
        expect(WorkspaceStatus::suspended($ws))->toBeTrue();
        Cache::forget(Generational::dataKey('ws-suspended', $ws, Generational::generation('ws-suspended', $ws))); // expired
        $fired = changeMidRead(isSuspensionRead(...), fn () => app(WorkspaceSuspensions::class)->reactivate($ws));

        expect(WorkspaceStatus::suspended($ws))->toBeTrue()
            ->and($fired())->toBeTrue()
            ->and(WorkspaceStatus::suspended($ws))->toBeFalse();
    });

    it('answers 423 on the very next request after the suspend call, with "active" cached before it', function (): void {
        $ws = $this->seller['workspace'];
        cachedStateSeller($this->seller)->getJson('/v1/inbox/conversations')->assertOk(); // "active" is now cached
        paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/suspend", ['reason' => 'Meta spam complaints #2291'])->assertOk();

        cachedStateSeller($this->seller)->getJson('/v1/inbox/conversations')->assertStatus(423)->assertJsonPath('code', 'workspace-suspended');

        paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/reactivate", ['reason' => 'resolved'])->assertOk();
        cachedStateSeller($this->seller)->getJson('/v1/inbox/conversations')->assertOk();
    });

    it('reads the database when the cache is down: a suspended workspace is never treated as active', function (): void {
        $ws = $this->seller['workspace'];
        expect(WorkspaceStatus::suspended($ws))->toBeFalse(); // "active" cached
        app(WorkspaceSuspensions::class)->suspend($ws, 'fraud');
        Exceptions::fake();
        Cache::shouldReceive('get')->andThrow(new RedisException('Connection refused'));

        expect(WorkspaceStatus::suspended($ws))->toBeTrue();
        Exceptions::assertReported(RedisException::class);
    });

    it('refuses the suspension, and keeps nothing, when the cache can\'t be bumped', function (): void {
        $ws = $this->seller['workspace'];
        Cache::shouldReceive('add')->andThrow(new RedisException('Connection refused'));

        expect(fn () => app(WorkspaceSuspensions::class)->suspend($ws, 'fraud'))->toThrow(RedisException::class);
        expect(Catalog::table('workspaces')->where('id', $ws)->value('suspended_at'))->toBeNull();
    });

    it('refuses the HQ suspend call as a whole when the cache can\'t be bumped: no suspension, no audit row', function (): void {
        $ws = $this->seller['workspace'];
        actAsStaff($this->staff);
        Cache::shouldReceive('add')->andThrow(new RedisException('Connection refused'));

        expect(fn () => app(AccountActions::class)->suspendWorkspace($ws, 'Meta spam complaints #2291'))->toThrow(RedisException::class);

        expect(Catalog::table('workspaces')->where('id', $ws)->value('suspended_at'))->toBeNull()
            ->and(Catalog::table('platform_audit_events')->where('action', 'workspace.suspended')->exists())->toBeFalse();
    });
});

describe('a suspension on a second shard', function (): void {
    beforeEach(function (): void {
        $this->shard2 = useSecondShard();
        config(['shards.placement' => 2]);
        $this->seller2 = ownerWithWorkspace('Shard Two');
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it('is seen at once, even with a read in flight', function (): void {
        $ws = $this->seller2['workspace'];
        expect(shardOf($ws)->getName())->toBe('shard_2');
        cachedStateSeller($this->seller2)->getJson('/v1/inbox/conversations')->assertOk();

        $fired = changeMidRead(isSuspensionRead(...), fn () => app(WorkspaceSuspensions::class)->suspend($ws, 'shard two spam'));
        Cache::forget(Generational::dataKey('ws-suspended', $ws, Generational::generation('ws-suspended', $ws))); // force a database read
        expect(WorkspaceStatus::suspended($ws))->toBeFalse()
            ->and($fired())->toBeTrue()
            ->and(WorkspaceStatus::suspended($ws))->toBeTrue();
        cachedStateSeller($this->seller2)->getJson('/v1/inbox/conversations')->assertStatus(423)->assertJsonPath('code', 'workspace-suspended');
    });

    it('a reactivation refused for a cache that can\'t be bumped leaves the shard\'s copy suspended too', function (): void {
        $ws = $this->seller2['workspace'];
        app(WorkspaceSuspensions::class)->suspend($ws, 'shard two spam');
        Cache::shouldReceive('add')->andThrow(new RedisException('Connection refused'));

        expect(fn () => app(WorkspaceSuspensions::class)->reactivate($ws))->toThrow(RedisException::class);
        expect(Catalog::table('workspaces')->where('id', $ws)->value('suspended_at'))->not->toBeNull()
            ->and(shardOf($ws)->table('workspaces')->where('id', $ws)->value('suspended_at'))->not->toBeNull();
    });
});

describe('features', function (): void {
    it('a read in flight while staff turn a feature on does not cache the old flags', function (): void {
        $ws = $this->seller['workspace'];
        config(['trik.features.risk' => 'none']);
        actAsStaff($this->staff);
        $fired = changeMidRead(
            fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "workspace_features"'),
            fn () => app(WorkspaceFeatures::class)->set($ws, 'risk', true, 'pilot week 1'),
        );

        expect(Features::enabled('risk', $ws))->toBeFalse()
            ->and($fired())->toBeTrue()
            ->and(Features::enabled('risk', $ws))->toBeTrue();
    });

    it('a sandbox flag set while a read is in flight is seen next', function (): void {
        $ws = $this->seller['workspace'];
        config(['trik.features.risk' => 'none']);
        $fired = changeMidRead(
            fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, '"sandbox" from "workspaces"'),
            function () use ($ws): void {
                Catalog::table('workspaces')->where('id', $ws)->update(['sandbox' => true]);
                Features::forget($ws); // the old name still invalidates
            },
        );

        expect(Features::enabled('risk', $ws))->toBeFalse()
            ->and($fired())->toBeTrue()
            ->and(Features::enabled('risk', $ws))->toBeTrue();
    });

    it('reads the catalog when the cache is down', function (): void {
        $ws = $this->seller['workspace'];
        config(['trik.features.risk' => 'none']);
        Catalog::table('workspace_features')->insert(['workspace_id' => $ws, 'feature' => 'risk', 'enabled' => true, 'reason' => 'x']);
        Exceptions::fake();
        Cache::shouldReceive('get')->andThrow(new RedisException('Connection refused'));

        expect(Features::enabled('risk', $ws))->toBeTrue();
        Exceptions::assertReported(RedisException::class);
    });
});

describe('maintenance mode', function (): void {
    it('a read in flight while staff turn it on does not cache "off"', function (): void {
        actAsStaff($this->staff);
        $fired = changeMidRead(
            fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "platform_maintenance"'),
            fn () => app(Announcements::class)->setMaintenance(true, null, 'Back in a few minutes.', 'database upgrade'),
        );

        expect(Maintenance::enabled())->toBeFalse()
            ->and($fired())->toBeTrue()
            ->and(Maintenance::enabled())->toBeTrue();
    });

    it('reads the catalog when the cache is down', function (): void {
        Catalog::table('platform_maintenance')->updateOrInsert(['id' => 1], ['enabled' => true, 'changed_by' => 'ops@trik.chat', 'changed_at' => now()]);
        Exceptions::fake();
        Cache::shouldReceive('get')->andThrow(new RedisException('Connection refused'));

        expect(Maintenance::enabled())->toBeTrue();
    });

    it('still fails open when neither the cache nor the catalog can be read', function (): void {
        Exceptions::fake();
        Cache::shouldReceive('get')->andThrow(new RedisException('Connection refused'));
        try {
            DB::select('select 1/0'); // the catalog's transaction is now aborted: every query on it fails
        } catch (Throwable) {
        }

        expect(Maintenance::state())->toBe(['enabled' => false, 'message_ar' => null, 'message_en' => null, 'since' => null]);
        Exceptions::assertReported(RedisException::class);
    });

    it('refuses the change, and keeps nothing, when the cache can\'t be bumped', function (): void {
        actAsStaff($this->staff);
        Cache::shouldReceive('add')->andThrow(new RedisException('Connection refused'));

        expect(fn () => app(Announcements::class)->setMaintenance(true, null, null, 'upgrade'))->toThrow(RedisException::class);
        expect(Catalog::table('platform_maintenance')->where('enabled', true)->exists())->toBeFalse()
            ->and(Catalog::table('platform_audit_events')->where('action', 'maintenance.on')->exists())->toBeFalse();
    });
});
