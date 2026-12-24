<?php

declare(strict_types=1);

use App\Support\Features\Decision;
use App\Support\Features\Features;
use App\Support\Features\Memo;
use App\Support\Features\Registry;
use App\Support\Features\Rollout;
use App\Support\Features\WorkspacePlans;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Billing\Application\AccessCache;
use Modules\Billing\Application\Subscriptions;
use Modules\Payments\Application\DepositGateways;
use Modules\Platform\Application\Features\FeatureRules;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Application\WorkspaceFeatures;
use Modules\Platform\Domain\PlatformRole;

require_once __DIR__.'/../PlatformHelpers.php';

/**
 * Feature flags v2 (FLAGS.md): the resolver's order (emergency off, override, lab, rule, config), dates evaluated when
 * read, percent steps, needs, plans, the cache, and Trik HQ's API.
 */
function ffStaff(array $staff): FeatureRules
{
    app(StaffContext::class)->set((string) $staff['user']->id, PlatformRole::Admin, (string) $staff['user']->email, 1);

    return app(FeatureRules::class);
}

/** Today's resolver, before v2: an override, then the lab, then config. */
function oldAnswer(string $feature, string $ws): bool
{
    $override = Catalog::table('workspace_features')->where('workspace_id', $ws)->where('feature', $feature)->value('enabled');
    if ($override !== null) {
        return (bool) $override;
    }
    if ((bool) Catalog::table('workspaces')->where('id', $ws)->value('sandbox')) {
        return true;
    }

    return Features::byConfig($feature, $ws);
}

function setOverride(string $ws, string $feature, ?bool $on, ?CarbonImmutable $endsAt = null): void
{
    Catalog::transaction(function () use ($ws, $feature, $on, $endsAt): void {
        Catalog::table('workspace_features')->where('workspace_id', $ws)->where('feature', $feature)->delete();
        if ($on !== null) {
            Catalog::table('workspace_features')->insert(['workspace_id' => $ws, 'feature' => $feature, 'enabled' => $on, 'reason' => 'test', 'ends_at' => $endsAt]);
        }
        Features::invalidate($ws);
    });
}

function makeLab(string $ws): void
{
    Catalog::transaction(function () use ($ws): void {
        Catalog::table('workspaces')->where('id', $ws)->update(['sandbox' => true]);
        Features::invalidate($ws);
    });
}

/** Puts the workspace on a plan: a running subscription (`trial` = trialing until $trialEnds). */
function putOnPlan(string $ws, string $plan, ?CarbonImmutable $trialEnds = null): void
{
    app(TenantContext::class)->run($ws, function () use ($ws, $plan, $trialEnds): void {
        app(Subscriptions::class)->ensure();
        DB::transaction(function () use ($ws, $plan, $trialEnds): void {
            DB::table('billing_subscriptions')->where('workspace_id', $ws)->update($plan === 'trial'
                ? ['status' => 'trialing', 'trial_ends_at' => $trialEnds ?? now()->addDays(14)]
                : ['status' => 'active', 'plan' => $plan, 'trial_ends_at' => null]);
            AccessCache::invalidate($ws);
        });
    });
}

beforeEach(function (): void {
    config(['trik.features.campaigns' => 'none', 'trik.features.risk' => 'none', 'trik.features.risk_actions' => 'all', 'trik.features.deposits' => 'all',
        'trik.features.automations' => 'all', 'trik.features.upsell' => 'none', 'trik.features.inbox' => 'all']);
    $this->staff = paUser(PlatformRole::Admin);
    $this->admin = paSignIn($this->staff);
    $this->a = ownerWithWorkspace('Laila Fashion');
    $this->b = ownerWithWorkspace('Nile Shoes');
    $this->ws = $this->a['workspace'];
});

describe('the resolver', function (): void {
    it('changes nothing with empty tables: every answer is today\'s', function (): void {
        $lab = ownerWithWorkspace('Lab')['workspace'];
        makeLab($lab);
        setOverride($this->ws, 'campaigns', true);
        setOverride($this->ws, 'inbox', false);
        config(['trik.features.upsell' => $this->b['workspace']]);
        expect(Catalog::table('platform_feature_rules')->count())->toBe(0);

        foreach ([$this->ws, $this->b['workspace'], $lab] as $ws) {
            foreach (Features::known() as $feature) {
                expect(Features::enabled($feature, $ws))->toBe(oldAnswer($feature, $ws), "{$feature} for {$ws}");
            }
            expect(Features::all($ws))->toBe(array_combine(Features::known(), array_map(fn ($f) => oldAnswer($f, $ws), Features::known())));
        }
        foreach (Features::known() as $feature) {
            expect(Features::enabled($feature, null))->toBe(Features::byConfig($feature, null));
        }
    });

    it('keeps today\'s answers for a feature without a rule while others have rules', function (): void {
        ffStaff($this->staff)->change('campaigns', ['state' => 'everyone'], 'launch');
        // deposits has no rule: its need risk is off by config, and it still follows config (on)
        expect(Features::enabled('deposits', $this->ws))->toBeTrue()
            ->and(Features::decide('deposits', $this->ws)->rule)->toBe(Decision::DEFAULT);
    });

    it('puts emergency off above everything, the lab and overrides included', function (): void {
        $rules = ffStaff($this->staff);
        $rules->change('campaigns', ['state' => 'everyone'], 'launch');
        setOverride($this->ws, 'campaigns', true);
        $lab = ownerWithWorkspace('Lab')['workspace'];
        makeLab($lab);
        expect(Features::enabled('campaigns', $this->ws))->toBeTrue();

        $rules->emergencyOff('campaigns', 'the test gateway answered a live seller');
        foreach ([$this->ws, $this->b['workspace'], $lab] as $ws) {
            expect(Features::decide('campaigns', $ws)->toArray())->toBe(['on' => false, 'rule' => Decision::EMERGENCY, 'detail' => null]);
        }
        $rules->emergencyLift('campaigns', 'gateway fixed');
        expect(Features::enabled('campaigns', $this->ws))->toBeTrue();
    });

    it('decides every precedence pair in order', function (): void {
        $rules = ffStaff($this->staff);
        $ws = $this->ws;

        // a rule beats config, both ways
        config(['trik.features.automations' => 'all']);
        $rules->change('automations', ['state' => 'off'], 'not yet');
        expect(Features::decide('automations', $ws)->rule)->toBe(Decision::OFF)->and(Features::enabled('automations', $ws))->toBeFalse();
        $rules->change('campaigns', ['state' => 'everyone'], 'launch');
        expect(Features::decide('campaigns', $ws)->rule)->toBe(Decision::EVERYONE);

        // an override beats the rule, both ways
        setOverride($ws, 'automations', true);
        expect(Features::decide('automations', $ws)->rule)->toBe(Decision::OVERRIDE)->and(Features::enabled('automations', $ws))->toBeTrue();
        setOverride($ws, 'campaigns', false);
        expect(Features::decide('campaigns', $ws)->rule)->toBe(Decision::OVERRIDE)->and(Features::enabled('campaigns', $ws))->toBeFalse();

        // the lab beats the rule, the override beats the lab
        $lab = $this->b['workspace'];
        makeLab($lab);
        expect(Features::decide('automations', $lab)->rule)->toBe(Decision::LAB);
        setOverride($lab, 'automations', false);
        expect(Features::decide('automations', $lab)->rule)->toBe(Decision::OVERRIDE)->and(Features::enabled('automations', $lab))->toBeFalse();

        // picked beats "not in the plan" and percent steps
        $rules->change('upsell', ['state' => 'plans', 'plans' => ['pro'], 'percent' => 0], 'pro only');
        expect(Features::decide('upsell', $ws)->rule)->toBe(Decision::NOT_IN_PLAN);
        $rules->pick('upsell', $ws, 'asked in ticket #2262');
        expect(Features::decide('upsell', $ws)->rule)->toBe(Decision::PICKED)->and(Features::enabled('upsell', $ws))->toBeTrue();

        // a need that is off beats even an override on (narrowing a need is allowed; widening past it is refused)
        $rules->change('risk', ['state' => 'everyone'], 'live');
        $rules->change('risk_actions', ['state' => 'everyone'], 'live');
        $rules->change('risk', ['state' => 'off'], 'stop the score');
        setOverride($ws, 'risk_actions', true);
        expect(Features::decide('risk_actions', $ws)->toArray())->toBe(['on' => false, 'rule' => Decision::NEEDS, 'detail' => 'risk']);
    });

    it('turns a release on at its minute when read, with no scheduler and no cache change', function (): void {
        $rules = ffStaff($this->staff);
        $rules->change('campaigns', ['state' => 'off'], 'start managed');
        $at = CarbonImmutable::now()->addHour()->startOfMinute();
        $rules->change('campaigns', ['state' => 'everyone', 'at' => $at->toIso8601String()], 'release');
        Features::all($this->ws); // warm the cache

        $this->travelTo($at->subSecond());
        Memo::flush();
        expect(Features::enabled('campaigns', $this->ws))->toBeFalse();
        $this->travelTo($at);
        Memo::flush();
        expect(Features::enabled('campaigns', $this->ws))->toBeTrue();
    });

    it('never turns anyone off when the percent goes up, and keeps picked customers outside the steps', function (): void {
        $rules = ffStaff($this->staff);
        $workspaces = [$this->ws, $this->b['workspace']];
        foreach (range(1, 18) as $i) {
            $workspaces[] = ownerWithWorkspace("Shop {$i}")['workspace'];
        }
        $rules->change('campaigns', ['state' => 'everyone', 'percent' => 10], 'step 1');
        $before = array_filter($workspaces, fn ($ws) => Features::enabled('campaigns', $ws));
        foreach ($workspaces as $ws) {
            expect(Features::enabled('campaigns', $ws))->toBe(Rollout::in('campaigns', $ws, 10));
        }
        $rules->change('campaigns', ['percent' => 50], 'step 2');
        $after = array_filter($workspaces, fn ($ws) => Features::enabled('campaigns', $ws));
        expect(array_diff($before, $after))->toBe([]);

        $out = array_values(array_diff($workspaces, $after))[0] ?? null;
        if ($out !== null) {
            expect(Features::decide('campaigns', $out)->toArray())->toBe(['on' => false, 'rule' => Decision::WAITING, 'detail' => '50']);
            $rules->pick('campaigns', $out, 'pilot');
            expect(Features::enabled('campaigns', $out))->toBeTrue();
        }
    });

    it('ends an override at its end date, and the scheduler removes it and audits', function (): void {
        $rules = ffStaff($this->staff);
        $rules->change('campaigns', ['state' => 'off'], 'managed');
        app(WorkspaceFeatures::class)->set($this->ws, 'campaigns', true, 'deposit pilot', CarbonImmutable::now()->addHour());
        expect(Features::enabled('campaigns', $this->ws))->toBeTrue();

        $this->travel(61)->minutes();
        Memo::flush();
        expect(Features::decide('campaigns', $this->ws)->rule)->toBe(Decision::OFF); // stopped counting, nothing written yet

        expect(Artisan::call('platform:features-tick'))->toBe(0);
        expect(Catalog::table('workspace_features')->where('workspace_id', $this->ws)->count())->toBe(0)
            ->and(Catalog::table('platform_audit_events')->where('action', 'flags.override_expired')->where('workspace_id', $this->ws)->count())->toBe(1);
    });

    it('follows the plan, a plan change and the end of the trial', function (): void {
        config(['trik.features.billing' => 'all']);
        $rules = ffStaff($this->staff);
        $rules->change('upsell', ['state' => 'plans', 'plans' => ['trial', 'pro']], 'by plan');
        expect(Features::decide('upsell', $this->ws)->rule)->toBe(Decision::NOT_IN_PLAN); // no subscription: no plan

        putOnPlan($this->ws, 'trial', CarbonImmutable::now()->addHour());
        expect(Features::decide('upsell', $this->ws)->toArray())->toBe(['on' => true, 'rule' => Decision::PLAN, 'detail' => 'trial']);
        $this->travel(61)->minutes();
        Memo::flush();
        expect(Features::enabled('upsell', $this->ws))->toBeFalse(); // the trial ended: nothing was written

        putOnPlan($this->ws, 'growth');
        expect(Features::decide('upsell', $this->ws)->toArray())->toBe(['on' => false, 'rule' => Decision::NOT_IN_PLAN, 'detail' => 'growth']);
        putOnPlan($this->ws, 'pro');
        expect(Features::enabled('upsell', $this->ws))->toBeTrue();
    });

    it('loads everything in two statements when nothing is cached, and the plan only once a feature is sold by plan', function (): void {
        ffStaff($this->staff)->change('campaigns', ['state' => 'everyone'], 'launch');
        Cache::flush();
        Memo::flush();
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        Features::all($this->ws);
        expect($queries)->toBe(2); // the workspace's state and the app-wide rules; no plan: nothing is sold by plan

        // cached before a feature was sold by plan: the plan is read once, then cached again
        putOnPlan($this->ws, 'growth');
        Features::all($this->ws);
        Catalog::table('platform_feature_changes')->update(['state' => 'plans', 'plans' => '["growth"]']);
        Catalog::transaction(fn () => Registry::invalidate());
        Memo::flush();
        expect(Features::decide('campaigns', $this->ws)->rule)->toBe(Decision::PLAN);
        Memo::flush();
        Features::all($this->ws);
        Memo::flush();
        $queries = 0;
        expect(Features::decide('campaigns', $this->ws)->rule)->toBe(Decision::PLAN)->and($queries)->toBe(0);
    });

    it('is one cached read: no query per feature, and another worker sees a change at once', function (): void {
        ffStaff($this->staff)->change('campaigns', ['state' => 'everyone'], 'launch');
        Features::all($this->ws);
        Memo::flush(); // a new request in another worker: Redis (here the array store) is shared, the memo is not
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $all = Features::all($this->ws);
        foreach (Features::known() as $feature) {
            Features::enabled($feature, $this->ws);
        }
        expect($queries)->toBe(0)->and($all['campaigns'])->toBeTrue();

        // a direct write isn't seen (cached)…
        Catalog::table('platform_feature_rules')->where('feature', 'campaigns')->update(['emergency_at' => now()]);
        Memo::flush();
        expect(Features::enabled('campaigns', $this->ws))->toBeTrue();
        // …until a change bumps the generation, which every HQ change does in its transaction
        Catalog::transaction(fn () => Registry::invalidate());
        Memo::flush();
        expect(Features::enabled('campaigns', $this->ws))->toBeFalse();
    });

    it('reads the plan of a workspace on a second shard, and counts it in HQ', function (): void {
        config(['trik.features.billing' => 'all']);
        ffStaff($this->staff)->change('upsell', ['state' => 'plans', 'plans' => ['pro']], 'pro only');
        useSecondShard();
        config(['shards.placement' => 2]);
        try {
            $owner2 = ownerWithWorkspace('Shard Two');
            expect(shardOf($owner2['workspace'])->getName())->toBe('shard_2');
            putOnPlan($owner2['workspace'], 'pro');
            app(TenantContext::class)->forget();

            expect(Features::decide('upsell', $owner2['workspace'])->toArray())->toBe(['on' => true, 'rule' => Decision::PLAN, 'detail' => 'pro']);
            inboxAs($owner2['headers'])->getJson('/v1/workspace/features')->assertOk()->assertJsonPath('data.features.upsell', true);
            $list = paAs($this->admin)->getJson('/v1/admin/features')->assertOk()->json('data.features');
            expect(collect($list)->firstWhere('feature', 'upsell')['on'])->toBe(1);
        } finally {
            app(TenantContext::class)->forget();
            if (! secondShardIsConfigured()) {
                DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
            }
            leaveSecondShard();
        }
    });

    it('keeps deposit links refused in production whatever the flag says', function (): void {
        ffStaff($this->staff)->change('deposit_links', ['state' => 'everyone', 'with_needs' => true], 'try');
        setOverride($this->ws, 'deposit_links', true);
        $this->app['env'] = 'production';
        config(['app.env' => 'production']);
        try {
            expect(app(DepositGateways::class)->forLinks($this->ws))->toBeNull();
        } finally {
            $this->app['env'] = 'testing';
            config(['app.env' => 'testing']);
        }
    });
});

describe('Trik HQ', function (): void {
    it('lists features with counts, and shows one with why', function (): void {
        $list = paAs($this->admin)->getJson('/v1/admin/features')->assertOk()->json('data');
        $campaigns = collect($list['features'])->firstWhere('feature', 'campaigns');
        expect($campaigns)->toMatchArray(['managed' => false, 'state' => 'default', 'config' => 'none', 'on' => 0])
            ->and($list['workspaces'])->toBeGreaterThanOrEqual(2);

        paAs($this->admin)->putJson("/v1/admin/features/campaigns/picks/{$this->ws}", ['reason' => 'pilot'])->assertOk()
            ->assertJsonPath('data.picks.0.workspace_id', $this->ws);
        $one = paAs($this->admin)->getJson('/v1/admin/features/campaigns')->assertOk()->json('data');
        expect($one['managed'])->toBeTrue()->and($one['by_rule'])->toHaveKey(Decision::DEFAULT)->and($one['history'][0]['action'])->toBe('features.picked');

        paAs($this->admin)->getJson('/v1/admin/features/teleport')->assertNotFound();
        paAs($this->admin)->getJson("/v1/admin/workspaces/{$this->ws}/features")->assertOk()
            ->assertJsonFragment(['feature' => 'campaigns', 'enabled' => false, 'rule' => Decision::DEFAULT]);
    });

    it('previews a change before saving it, and saves it with a reason and a fresh code', function (): void {
        $preview = paAs($this->admin)->postJson('/v1/admin/features/campaigns/preview', ['state' => 'everyone'])->assertOk()->json('data');
        expect($preview['changes']['campaigns']['turns_on'])->toBeGreaterThanOrEqual(2)->and($preview['needs'])->toBe([]);
        expect(Catalog::table('platform_feature_changes')->count())->toBe(0); // nothing saved

        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['state' => 'everyone'])->assertUnprocessable(); // a reason
        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['state' => 'sideways', 'reason' => 'launch'])->assertUnprocessable();
        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['state' => 'plans', 'plans' => ['platinum'], 'reason' => 'launch'])
            ->assertUnprocessable()->assertJsonPath('code', 'unknown-plan');
        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['state' => 'everyone', 'seller_view' => 'locked', 'stage' => 'beta', 'reason' => 'launch'])
            ->assertOk()->assertJsonPath('data.state', 'everyone')->assertJsonPath('data.stage', 'beta')->assertJsonPath('data.result.changes.campaigns.turns_on', $preview['changes']['campaigns']['turns_on']);
        expect(Features::enabled('campaigns', $this->ws))->toBeTrue()
            ->and(Catalog::table('platform_audit_events')->where('action', 'features.changed')->where('target_id', 'campaigns')->value('reason'))->toBe('launch');

        $this->travel(11)->minutes();
        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['state' => 'off', 'reason' => 'stop'])->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
    });

    it('refuses a change made on an old version, with the feature as it is now', function (): void {
        $url = '/v1/admin/features/campaigns';
        expect(paAs($this->admin)->getJson($url)->assertOk()->json('data.version'))->toBe('none');
        $v1 = paAs($this->admin)->patchJson($url, ['state' => 'picked', 'reason' => 'pilot', 'expected_version' => 'none'])->assertOk()->json('data.version');
        expect($v1)->toMatch('/^[0-9a-f]{32}$/');
        // somebody else saves in between
        $v2 = paAs($this->admin)->patchJson($url, ['stage' => 'beta', 'reason' => 'label'])->assertOk()->json('data.version');
        expect($v2)->not->toBe($v1);
        paAs($this->admin)->patchJson($url, ['state' => 'everyone', 'reason' => 'launch', 'expected_version' => $v1])->assertConflict()
            ->assertJsonPath('code', 'feature-changed')->assertJsonPath('current.version', $v2)->assertJsonPath('current.stage', 'beta')->assertJsonPath('current.state', 'picked');
        paAs($this->admin)->postJson("{$url}/pause", ['reason' => 'wait', 'expected_version' => $v1])->assertConflict();
        $v3 = paAs($this->admin)->postJson("{$url}/pause", ['reason' => 'wait', 'expected_version' => $v2])->assertOk()->json('data.version');
        $list = collect(paAs($this->admin)->getJson('/v1/admin/features')->assertOk()->json('data.features'))->pluck('version', 'feature');
        expect($list['campaigns'])->toBe($v3)->and($list['billing'])->toBe('none');

        // stopping never waits for a reload
        paAs($this->admin)->postJson("{$url}/emergency-off", ['reason' => 'broken', 'expected_version' => $v3])->assertUnprocessable();
        paAs($this->admin)->postJson("{$url}/emergency-off", ['reason' => 'broken'])->assertOk();
    });

    it('asks to turn the needs on in the same change, and never in a cycle', function (): void {
        paAs($this->admin)->patchJson('/v1/admin/features/risk_actions', ['state' => 'everyone', 'reason' => 'launch'])
            ->assertStatus(409)->assertJsonPath('code', 'feature-needs')->assertJsonPath('needs.0.feature', 'risk');
        expect(Features::enabled('risk_actions', $this->ws))->toBeTrue(); // nothing saved: still config

        paAs($this->admin)->patchJson('/v1/admin/features/risk_actions', ['state' => 'plans', 'plans' => ['growth'], 'with_needs' => true, 'reason' => 'launch'])->assertOk()
            ->assertJsonPath('data.result.widens', []); // nobody is on growth: nothing to widen yet
        paAs($this->admin)->patchJson('/v1/admin/features/risk_actions', ['state' => 'everyone', 'with_needs' => true, 'reason' => 'launch'])->assertOk()
            ->assertJsonPath('data.result.widens', ['risk']);
        paAs($this->admin)->patchJson('/v1/admin/features/deposits', ['state' => 'everyone', 'reason' => 'launch'])->assertOk();
        Memo::flush();
        expect(Features::enabled('deposits', $this->ws))->toBeTrue()->and(Features::enabled('risk', $this->ws))->toBeTrue()
            ->and(Features::decide('risk', $this->ws)->rule)->toBe(Decision::EVERYONE)
            ->and(Catalog::table('platform_feature_changes')->where('feature', 'risk')->value('reason'))->toBe('Needed by risk_actions: launch');

        // turning the need off turns its dependents off, with that as the reason
        $preview = paAs($this->admin)->postJson('/v1/admin/features/risk/preview', ['state' => 'off'])->assertOk()->json('data.changes');
        expect($preview)->toHaveKeys(['risk', 'risk_actions', 'deposits']);
        paAs($this->admin)->patchJson('/v1/admin/features/risk', ['state' => 'off', 'reason' => 'pause risk'])->assertOk();
        expect(Features::decide('deposits', $this->ws)->toArray())->toBe(['on' => false, 'rule' => Decision::NEEDS, 'detail' => 'risk_actions']);
    });

    it('rolls out in steps, pauses, resumes without jumping steps, rolls back and reschedules', function (): void {
        $now = CarbonImmutable::now()->startOfMinute();
        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['state' => 'everyone', 'reason' => 'deposits beta', 'steps' => [
            ['percent' => 5], ['percent' => 25, 'at' => $now->addDay()->toIso8601String()], ['percent' => 100, 'at' => $now->addDays(2)->toIso8601String()],
        ]])->assertOk()->assertJsonPath('data.percent', 5)->assertJsonPath('data.next_change.held', false);
        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['percent' => 50, 'reason' => 'x x x', 'steps' => [['percent' => 60]]])->assertUnprocessable();
        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['reason' => 'x x x', 'steps' => [['percent' => 60], ['percent' => 40]]])
            ->assertUnprocessable()->assertJsonPath('code', 'steps-out-of-order');

        paAs($this->admin)->postJson('/v1/admin/features/campaigns/pause', ['reason' => 'errors at 2%'])->assertOk();
        paAs($this->admin)->postJson('/v1/admin/features/campaigns/pause', ['reason' => 'again'])->assertStatus(409);
        $this->travel(3)->days();
        $this->admin = paSignIn($this->staff);
        Memo::flush();
        expect(Registry::rule('campaigns')?->percent)->toBe(5); // held: no step ran during the pause

        paAs($this->admin)->postJson('/v1/admin/features/campaigns/resume', ['reason' => 'fixed'])->assertOk();
        Memo::flush();
        expect(Registry::rule('campaigns')?->percent)->toBe(5); // the steps moved by three days: one more day to 25%
        $this->travel(1)->days();
        $this->travel(1)->minutes();
        $this->admin = paSignIn($this->staff);
        Memo::flush();
        expect(Registry::rule('campaigns')?->percent)->toBe(25);

        paAs($this->admin)->postJson('/v1/admin/features/campaigns/rollback', ['percent' => 5, 'reason' => 'tickets'])->assertOk()
            ->assertJsonPath('data.percent', 5);
        expect(Registry::rule('campaigns')?->pausedAt)->not->toBeNull();

        $last = Catalog::table('platform_feature_changes')->where('feature', 'campaigns')->where('percent', 100)->value('id');
        paAs($this->admin)->patchJson("/v1/admin/features/campaigns/changes/{$last}", ['at' => CarbonImmutable::now()->addDays(9)->toIso8601String(), 'reason' => 'after the holiday'])->assertOk();
        $done = Catalog::table('platform_feature_changes')->where('feature', 'campaigns')->where('percent', 25)->value('id');
        paAs($this->admin)->deleteJson("/v1/admin/features/campaigns/changes/{$done}", ['reason' => 'x x x'])->assertStatus(409)->assertJsonPath('code', 'change-applied');
        paAs($this->admin)->deleteJson("/v1/admin/features/upsell/changes/{$last}", ['reason' => 'x x x'])->assertNotFound();
        paAs($this->admin)->deleteJson("/v1/admin/features/campaigns/changes/{$last}", ['reason' => 'not this year'])->assertOk();

        $calendar = paAs($this->admin)->getJson('/v1/admin/features/releases?from='.urlencode($now->subDay()->toIso8601String()))->assertOk()->json('data.releases');
        expect(collect($calendar)->pluck('status')->unique()->sort()->values()->all())->toContain('cancelled', 'done');
    });

    it('pauses all releases, and the scheduler records a release once', function (): void {
        $at = CarbonImmutable::now()->addHour();
        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['state' => 'everyone', 'at' => $at->toIso8601String(), 'reason' => 'release'])->assertOk();
        paAs($this->admin)->postJson('/v1/admin/features/releases/pause', ['reason' => 'holiday freeze'])->assertOk()->assertJsonPath('data.releases_paused_at', fn ($v) => $v !== null);
        $this->travel(2)->hours();
        $this->admin = paSignIn($this->staff);
        Memo::flush();
        expect(Features::enabled('campaigns', $this->ws))->toBeFalse();
        Artisan::call('platform:features-tick');
        expect(Catalog::table('platform_audit_events')->where('action', 'features.release_ran')->count())->toBe(0);

        paAs($this->admin)->postJson('/v1/admin/features/releases/resume', ['reason' => 'back'])->assertOk();
        $this->travel(2)->hours();
        Memo::flush();
        expect(Features::enabled('campaigns', $this->ws))->toBeTrue();
        Artisan::call('platform:features-tick');
        Artisan::call('platform:features-tick');
        expect(Catalog::table('platform_audit_events')->where('action', 'features.release_ran')->where('target_id', 'campaigns')->count())->toBe(1);
    });

    it('changes the plan matrix only with a choice for current customers', function (): void {
        config(['trik.features.billing' => 'all']);
        putOnPlan($this->ws, 'growth');
        putOnPlan($this->b['workspace'], 'pro');
        $owner = paSignIn(paUser(PlatformRole::Owner));
        paAs($owner)->patchJson('/v1/admin/features/upsell', ['state' => 'plans', 'plans' => ['growth', 'pro'], 'reason' => 'sold by plan'])->assertOk();
        expect(Features::enabled('upsell', $this->ws))->toBeTrue();

        $matrix = paAs($owner)->getJson('/v1/admin/features/plans')->assertOk()->json('data');
        expect(collect($matrix['features'])->firstWhere('feature', 'upsell')['plans'])->toBe(['growth', 'pro'])
            ->and(collect($matrix['plans'])->firstWhere('key', 'growth')['workspaces'])->toBeGreaterThanOrEqual(1);

        $change = ['changes' => [['feature' => 'upsell', 'plan' => 'growth', 'included' => false]]];
        paAs($this->admin)->putJson('/v1/admin/features/plans', [...$change, 'keep' => 'renewal', 'reason' => 'x x x'])->assertForbidden(); // the owner's
        paAs($owner)->postJson('/v1/admin/features/plans/preview', $change)->assertOk()->assertJsonPath('data.changes.upsell.turns_off', 1);
        paAs($owner)->putJson('/v1/admin/features/plans', [...$change, 'reason' => 'pro only'])->assertUnprocessable()->assertJsonPath('code', 'choice-required');
        paAs($owner)->putJson('/v1/admin/features/plans', [['feature' => 'campaigns', 'plan' => 'growth', 'included' => true]] + ['reason' => 'x x x'])->assertUnprocessable();

        paAs($owner)->putJson('/v1/admin/features/plans', [...$change, 'keep' => 'renewal', 'reason' => 'pro only'])->assertOk()->assertJsonPath('data.result.kept', 1);
        Memo::flush();
        expect(Features::decide('upsell', $this->ws)->rule)->toBe(Decision::OVERRIDE) // kept until the term ends
            ->and(Catalog::table('workspace_features')->where('workspace_id', $this->ws)->where('feature', 'upsell')->value('ends_at'))->not->toBeNull()
            ->and(Features::decide('upsell', $this->b['workspace'])->rule)->toBe(Decision::PLAN);
    });

    it('refuses a plan matrix saved on an old version of a feature', function (): void {
        $this->hq = paSignIn(paUser(PlatformRole::Owner));
        $url = '/v1/admin/features/plans';
        $seen = paAs($this->hq)->patchJson('/v1/admin/features/campaigns', ['state' => 'plans', 'plans' => ['growth'], 'reason' => 'sold'])->assertOk()->json('data.version');
        expect(collect(paAs($this->hq)->getJson($url)->json('data.features'))->firstWhere('feature', 'campaigns')['version'])->toBe($seen);
        paAs($this->hq)->patchJson('/v1/admin/features/campaigns', ['stage' => 'live', 'reason' => 'label'])->assertOk();
        $body = ['changes' => [['feature' => 'campaigns', 'plan' => 'starter', 'included' => true]], 'reason' => 'more'];
        paAs($this->hq)->putJson($url, [...$body, 'expected_versions' => ['campaigns' => $seen]])->assertConflict()->assertJsonPath('code', 'feature-changed')->assertJsonPath('feature', 'campaigns');
        paAs($this->hq)->putJson($url, $body)->assertOk();
    });

    it('lets support look but not change, and sellers reach none of it', function (): void {
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->getJson('/v1/admin/features')->assertOk();
        paAs($support)->patchJson('/v1/admin/features/campaigns', ['state' => 'everyone', 'reason' => 'x x x'])->assertForbidden();
        paAs($support)->putJson("/v1/admin/features/campaigns/picks/{$this->ws}", ['reason' => 'x x x'])->assertForbidden();
        paAs($support)->postJson('/v1/admin/features/campaigns/emergency-off', ['reason' => 'x x x'])->assertForbidden();

        app('auth')->forgetGuards();
        foreach ([['get', '/v1/admin/features'], ['patch', '/v1/admin/features/campaigns'], ['post', '/v1/admin/features/campaigns/emergency-off'], ['put', "/v1/admin/features/campaigns/picks/{$this->ws}"], ['get', '/v1/admin/features/plans']] as [$method, $path]) {
            test()->flushHeaders()->withHeaders($this->a['headers'])->json($method, $path, ['state' => 'everyone', 'reason' => 'x x x'])->assertNotFound();
        }
        paAs($this->admin)->putJson('/v1/admin/features/campaigns/picks/'.Str::uuid(), ['reason' => 'x x x'])->assertNotFound();
    });
});

/** A workspace's subscription, in another status (the write every billing change makes). */
function setSubscription(string $ws, array $values): void
{
    app(TenantContext::class)->run($ws, fn () => DB::transaction(function () use ($ws, $values): void {
        DB::table('billing_subscriptions')->where('workspace_id', $ws)->update($values);
        AccessCache::invalidate($ws);
    }));
}

describe('what must never happen', function (): void {
    it('never leaves a feature on when staff stop one it needs, even without a rule of its own', function (): void {
        config(['trik.features.risk' => 'all']);
        $rules = ffStaff($this->staff);
        expect(Features::enabled('deposits', $this->ws))->toBeTrue();
        $rules->emergencyOff('risk', 'the score is wrong');
        expect(Features::decide('deposits', $this->ws)->toArray())->toBe(['on' => false, 'rule' => Decision::NEEDS, 'detail' => 'risk_actions'])
            ->and(Features::decide('risk_actions', $this->ws)->detail)->toBe('risk');
        $rules->emergencyLift('risk', 'fixed');
        expect(Features::enabled('deposits', $this->ws))->toBeTrue();
    });

    it('changes nobody\'s features when staff only label, pause, pick for or stop and restart a feature', function (): void {
        $rules = ffStaff($this->staff); // risk_actions is on by config while the risk it needs is off by config: as today
        $before = Features::all($this->b['workspace']);
        $rules->change('risk_actions', ['stage' => 'beta', 'seller_view' => 'locked'], 'label');
        $rules->pause('risk_actions', 'hold');
        $rules->pick('deposits', $this->ws, 'pilot');
        $rules->emergencyOff('upsell', 'stop');
        $rules->emergencyLift('upsell', 'go');
        expect(Features::all($this->b['workspace']))->toBe($before);
    });

    it('answers for system work as "all" does once a feature is on for everyone', function (): void {
        $rules = ffStaff($this->staff);
        $rules->change('campaigns', ['state' => 'everyone', 'percent' => 50], 'half');
        expect(Features::enabled('campaigns', null))->toBeFalse();
        $rules->change('campaigns', ['percent' => 100], 'all');
        expect(Features::enabled('campaigns', null))->toBeTrue();
    });

    it('keeps a paused feature waiting when all releases are resumed', function (): void {
        $rules = ffStaff($this->staff);
        $rules->change('campaigns', ['state' => 'everyone', 'at' => now()->addHour()->toIso8601String()], 'release');
        $rules->pauseReleases('holiday');
        $this->travel(2)->hours();
        $rules->pause('campaigns', 'not ready');
        $this->travel(1)->hours();
        $rules->resumeReleases('back');
        Memo::flush();
        expect(Features::enabled('campaigns', $this->ws))->toBeFalse(); // still paused on its own
        $rules->resume('campaigns', 'ready');
        Memo::flush();
        expect(Features::enabled('campaigns', $this->ws))->toBeFalse(); // its hour starts again from the pause
        $this->travel(61)->minutes();
        Memo::flush();
        expect(Features::enabled('campaigns', $this->ws))->toBeTrue();
    });

    it('never lets a waiting step take a feature back after "everyone now"', function (): void {
        $rules = ffStaff($this->staff);
        $rules->change('campaigns', ['state' => 'everyone', 'steps' => [['percent' => 1], ['percent' => 2, 'at' => now()->addDay()->toIso8601String()]]], 'steps');
        $rules->change('campaigns', ['percent' => 100], 'go to 100% now');
        $this->travel(2)->days();
        Memo::flush();
        expect(Registry::rule('campaigns')?->percent)->toBe(100);
        // a lower percent is a roll back, made now: it can't be scheduled
        expect(fn () => $rules->change('campaigns', ['percent' => 10, 'at' => now()->addDay()->toIso8601String()], 'later'))
            ->toThrow(Problem::class);
    });

    it('refuses to move a step past the next one', function (): void {
        $rules = ffStaff($this->staff);
        $rules->change('campaigns', ['state' => 'everyone', 'steps' => [['percent' => 1], ['percent' => 25, 'at' => now()->addDay()->toIso8601String()], ['percent' => 60, 'at' => now()->addDays(2)->toIso8601String()]]], 'steps');
        $step = (string) Catalog::table('platform_feature_changes')->where('feature', 'campaigns')->where('percent', 25)->value('id');
        expect(fn () => $rules->reschedule('campaigns', $step, CarbonImmutable::now()->addDays(3), 'later'))->toThrow(Problem::class);
        $rules->reschedule('campaigns', $step, CarbonImmutable::now()->addHours(30), 'a bit later');
        expect(Catalog::table('platform_feature_changes')->where('id', $step)->value('scheduled'))->toBeTrue();
    });

    it('shows customers a rollout would take the feature from on the way, not only at the end', function (): void {
        config(['trik.features.billing' => 'all']);
        $rules = ffStaff($this->staff);
        putOnPlan($this->ws, 'growth');
        $rules->change('campaigns', ['state' => 'plans', 'plans' => ['growth']], 'growth');
        $preview = $rules->preview('campaigns', ['state' => 'everyone', 'steps' => [['percent' => 1], ['percent' => 100, 'at' => now()->addDay()->toIso8601String()]]]);
        expect(Rollout::in('campaigns', $this->ws, 1))->toBe(($preview['changes']['campaigns']['turns_off'] ?? 0) === 0);
    });

    it('widens a need without taking it from anyone, and for picked customers too', function (): void {
        config(['trik.features.risk' => $this->b['workspace']]); // a pilot named in the config
        $rules = ffStaff($this->staff);
        $rules->change('risk_actions', ['state' => 'picked'], 'pilot');
        expect(Features::enabled('risk', $this->b['workspace']))->toBeTrue();
        $rules->pick('risk_actions', $this->ws, 'pilot');
        $result = $rules->change('risk_actions', ['state' => 'picked', 'with_needs' => true], 'pilot with its needs');
        expect($result['widens'])->toBe(['risk'])
            ->and(Features::enabled('risk_actions', $this->ws))->toBeTrue()
            ->and(Features::enabled('risk', $this->b['workspace']))->toBeTrue()
            ->and($result['changes']['risk']['turns_off'] ?? 0)->toBe(0);
    });

    it('does not widen a need only because staff turned it off for one shop', function (): void {
        config(['trik.features.risk' => 'all']);
        setOverride($this->ws, 'risk', false);
        $result = ffStaff($this->staff)->change('risk_actions', ['state' => 'picked'], 'pilot'); // no 409
        expect($result['widens'])->toBe([])->and(Registry::rule('risk'))->toBeNull();
    });

    it('takes a feature out of a plan only through the plan matrix, which asks what customers keep', function (): void {
        config(['trik.features.billing' => 'all']);
        $rules = ffStaff($this->staff);
        putOnPlan($this->ws, 'growth');
        $rules->change('campaigns', ['state' => 'plans', 'plans' => ['growth', 'pro']], 'by plan');
        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['plans' => ['pro'], 'reason' => 'pro only'])
            ->assertUnprocessable()->assertJsonPath('code', 'choice-required');
        expect(Features::enabled('campaigns', $this->ws))->toBeTrue();
        paAs($this->admin)->patchJson('/v1/admin/features/campaigns', ['plans' => ['growth', 'pro', 'starter'], 'reason' => 'more plans'])->assertOk();
    });

    it('refuses to add a feature to a plan that lacks what it needs, unless both are ticked', function (): void {
        config(['trik.features.billing' => 'all']);
        $rules = ffStaff($this->staff);
        putOnPlan($this->ws, 'growth');
        $rules->change('risk', ['state' => 'plans', 'plans' => ['pro']], 'by plan');
        $rules->change('risk_actions', ['state' => 'plans', 'plans' => ['pro']], 'by plan');
        $add = static fn (string $feature): array => ['feature' => $feature, 'plan' => 'growth', 'included' => true];
        expect(fn () => $rules->changePlans([$add('risk_actions')], null, 'growth too'))->toThrow(Problem::class);
        $rules->changePlans([$add('risk_actions'), $add('risk')], null, 'growth too');
        expect(Features::enabled('risk_actions', $this->ws))->toBeTrue();
    });

    it('keeps a customer\'s feature on a plan change even when an ended override is still stored', function (): void {
        config(['trik.features.billing' => 'all']);
        $rules = ffStaff($this->staff);
        putOnPlan($this->ws, 'growth');
        $rules->change('campaigns', ['state' => 'plans', 'plans' => ['growth']], 'by plan');
        setOverride($this->ws, 'campaigns', false, CarbonImmutable::now()->subMinute());
        expect(Features::enabled('campaigns', $this->ws))->toBeTrue();
        $rules->changePlans([['feature' => 'campaigns', 'plan' => 'growth', 'included' => false]], 'forever', 'pro only');
        expect(Features::decide('campaigns', $this->ws)->rule)->toBe(Decision::OVERRIDE)->and(Features::enabled('campaigns', $this->ws))->toBeTrue();
    });

    it('asks for a fresh code to pick a customer, like an override', function (): void {
        $this->travel(11)->minutes();
        paAs($this->admin)->putJson("/v1/admin/features/campaigns/picks/{$this->ws}", ['reason' => 'pilot'])->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
        paAs($this->admin)->deleteJson("/v1/admin/features/campaigns/picks/{$this->ws}", ['reason' => 'pilot'])->assertUnauthorized();
    });

    it('answers as today when the plan can\'t be read, turns nothing on, and keeps nothing', function (): void {
        ffStaff($this->staff)->change('upsell', ['state' => 'plans', 'plans' => ['growth']], 'by plan');
        putOnPlan($this->ws, 'growth');
        setOverride($this->ws, 'campaigns', true);
        $down = new class implements WorkspacePlans
        {
            public function of(string $workspaceId): ?array
            {
                throw new RuntimeException('shard down');
            }

            public function all(): array
            {
                return [];
            }

            public function keys(): array
            {
                return ['trial'];
            }

            public function offered(): array
            {
                return [];
            }

            public function names(): array
            {
                return [];
            }
        };
        $billing = app(WorkspacePlans::class);
        app()->instance(WorkspacePlans::class, $down);
        expect(Features::enabled('inbox', $this->ws))->toBeTrue()
            ->and(Features::enabled('campaigns', $this->ws))->toBeTrue()
            ->and(Features::enabled('upsell', $this->ws))->toBeFalse();
        app()->instance(WorkspacePlans::class, $billing);
        Memo::flush();
        expect(Features::enabled('upsell', $this->ws))->toBeTrue(); // the failed read was not cached
    });

    it('keeps the plan through past due and suspension, and ends it with the subscription', function (): void {
        config(['trik.features.billing' => 'all']);
        ffStaff($this->staff)->change('upsell', ['state' => 'plans', 'plans' => ['growth']], 'by plan');
        putOnPlan($this->ws, 'growth');
        setSubscription($this->ws, ['status' => 'past_due', 'past_due_since' => now()]);
        expect(Features::enabled('upsell', $this->ws))->toBeTrue();
        Catalog::table('workspaces')->where('id', $this->ws)->update(['suspended_at' => now()]);
        Memo::flush();
        expect(Features::enabled('upsell', $this->ws))->toBeTrue(); // the suspension blocks the workspace, not the flag
        foreach (['cancelled', 'expired'] as $status) {
            setSubscription($this->ws, ['status' => $status]);
            expect(Features::enabled('upsell', $this->ws))->toBeFalse();
        }
    });

    it('forgets a plan that was never saved: read inside a change that rolled back', function (): void {
        ffStaff($this->staff)->change('upsell', ['state' => 'plans', 'plans' => ['pro']], 'by plan');
        putOnPlan($this->ws, 'growth');
        app(TenantContext::class)->run($this->ws, function (): void {
            DB::beginTransaction();
            DB::table('billing_subscriptions')->where('workspace_id', $this->ws)->update(['plan' => 'pro']);
            AccessCache::invalidate($this->ws);
            expect(Features::enabled('upsell', $this->ws))->toBeTrue(); // what an event written in the change reads
            DB::rollBack();
        });
        expect(Features::enabled('upsell', $this->ws))->toBeFalse();
    });

    it('turns nothing on when the previous release comes back after the rollback guard', function (): void {
        config(['profit.ad_spend_driver' => 'live']); // the other drivers: the next test
        $rules = ffStaff($this->staff);
        $lab = ownerWithWorkspace('Lab')['workspace'];
        makeLab($lab);
        $rules->change('automations', ['state' => 'off'], 'not yet');   // on by config
        $rules->change('campaigns', ['state' => 'everyone'], 'launch');
        $rules->emergencyOff('campaigns', 'stop');
        setOverride($this->ws, 'campaigns', true);
        setOverride($this->ws, 'upsell', true, CarbonImmutable::now()->subMinute());
        $workspaces = [$this->ws, $this->b['workspace'], $lab];
        $now = array_map(fn (string $ws): array => Features::all($ws), $workspaces);

        expect(oldAnswer('automations', $this->ws))->toBeTrue()->and(oldAnswer('campaigns', $lab))->toBeTrue()->and(oldAnswer('upsell', $this->ws))->toBeTrue();
        expect(Artisan::call('platform:features-rollback-guard'))->toBe(0);
        expect(oldAnswer('automations', $this->ws))->toBeTrue(); // shows only: nothing written without --apply
        expect(Artisan::call('platform:features-rollback-guard', ['--apply' => true]))->toBe(0);
        Memo::flush();
        foreach ($workspaces as $i => $ws) {
            expect(Features::all($ws))->toBe($now[$i]); // this release answers the same
            foreach (Features::known() as $feature) {
                expect(! oldAnswer($feature, $ws) || $now[$i][$feature])->toBeTrue("{$feature} turned on for {$ws}");
            }
        }
        // back on this release later: the guard ends by itself
        $rules->emergencyLift('campaigns', 'fixed');
        $this->travel(25)->hours();
        Memo::flush();
        expect(Features::enabled('campaigns', $this->b['workspace']))->toBeTrue()->and(Features::enabled('automations', $lab))->toBeTrue();
    });

    // v1.7.0 reads every PROFIT_AD_SPEND_DRIVER but `live` as the fake source: a shop with ad_spend would see invented spend
    it('guards ad spend against the previous release inventing it, unless the driver is live', function (string $driver, bool $guarded): void {
        config(['profit.ad_spend_driver' => $driver, 'trik.features.ad_spend' => 'none']);
        $lab = ownerWithWorkspace('Lab')['workspace'];
        makeLab($lab);
        setOverride($this->ws, 'ad_spend', true);
        expect(oldAnswer('ad_spend', $this->ws))->toBeTrue()->and(oldAnswer('ad_spend', $this->b['workspace']))->toBeFalse();

        Artisan::call('platform:features-rollback-guard');
        $shown = Artisan::output();
        expect(str_contains($shown, 'ad_spend: 1 workspaces'))->toBe($guarded)
            ->and(str_contains($shown, 'invented ad spend'))->toBe($guarded)
            ->and(oldAnswer('ad_spend', $this->ws))->toBeTrue(); // shows only

        Artisan::call('platform:features-rollback-guard', ['--apply' => true]);
        expect(oldAnswer('ad_spend', $this->ws))->toBe(! $guarded)
            ->and(oldAnswer('ad_spend', $lab))->toBeTrue(); // a lab workspace always has the fake source
    })->with(['none' => ['none', true], 'live' => ['live', false]]);
});
