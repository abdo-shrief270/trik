<?php

declare(strict_types=1);

namespace App\Support\Features;

use App\Support\Cache\Generational;
use App\Support\Realtime\Live;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Which features a workspace has: the one resolver behind enabled(), all() and the "feature:" middleware (#422,
 * feature flags v2). Who wins, in order:
 *  1. **emergency off** (a feature stopped for the whole app, System Lab included);
 *  2. the workspace's own **override** in `workspace_features` (set by staff in Trik HQ), on or off, until its end date;
 *  3. System Lab (sandbox) workspaces get every feature (ADR 0014);
 *  4. the feature's **rule** (platform_feature_rules and its changes, Registry): off, picked customers, by plan (the
 *     workspace's plan, WorkspacePlans; picked customers too) or everyone, each in percent steps (Rollout);
 *  5. no rule: the config default, `trik.features.*`: 'all', 'none', or a comma-separated list of workspace ids.
 * Then every feature it needs (Dependencies) must be on, or it is off: for a feature whose rule decides (any state but
 * "default"), and for any feature when a rule or an emergency off is what turned the need off.
 * With empty v2 tables every answer is exactly what it was before (overrides, the lab, config).
 *
 * A workspace's overrides, picks, sandbox flag and plan are cached in the shared cache (Redis) for 5 minutes under a
 * generation (Generational, #514) that every change bumps, so all Octane workers see a change at once and a read in
 * flight during the change can't put the old state back; the app-wide rules are one more cached entry (Registry). Dates
 * (releases, override ends, the trial's end) are evaluated when read. Cache down: read from the databases directly,
 * never a default. Reads `workspaces`, `workspace_features` and `platform_feature_*` directly: registry tables (no
 * row-level security), and this runs outside any one module.
 *
 * @phpstan-type Override array{enabled: bool, ends_at: int|null, updated_at: int|null}
 * @phpstan-type Plan array{plan: string, until: string|null, period_end: string|null}
 * @phpstan-type State array{sandbox: bool, overrides: array<string, Override>, picks: array<string, int|null>, plan: Plan|null, plan_checked?: bool}
 */
final class Features
{
    /** The previous release's entry name (bumped too, while both releases may serve). */
    private const string PREVIOUS_NAME = 'features';

    private const string NAME = 'features-v2';

    private const int TTL = 300;

    /** @return list<string> the features Trik knows (the config keys) */
    public static function known(): array
    {
        /** @var array<string, mixed> $config */
        $config = config('trik.features', []);

        return array_keys($config);
    }

    public static function enabled(string $feature, ?string $workspaceId): bool
    {
        return self::decide($feature, $workspaceId)->on;
    }

    /**
     * Every known feature and whether it is on for the workspace (what clients show or hide, #32): the same rules as
     * enabled() and the "feature:" middleware, from one cached read.
     *
     * @return array<string, bool>
     */
    public static function all(string $workspaceId): array
    {
        return array_map(static fn (Decision $d): bool => $d->on, self::decideAll($workspaceId));
    }

    /** @return array<string, Decision> every known feature, decided for the workspace */
    public static function decideAll(string $workspaceId): array
    {
        $state = self::state($workspaceId);
        $rules = Registry::rules();
        $memo = [];
        $out = [];
        foreach (self::known() as $feature) {
            $out[$feature] = self::resolve($feature, $workspaceId, $state, $rules, $memo);
        }

        return $out;
    }

    /** One feature, with the rule that decided it. */
    public static function decide(string $feature, ?string $workspaceId): Decision
    {
        $state = $workspaceId !== null ? self::state($workspaceId) : null;
        $memo = [];

        return self::resolve($feature, $workspaceId, $state, Registry::rules(), $memo);
    }

    /**
     * The resolver itself, from state already loaded: HQ evaluates every workspace with it (counts and previews).
     *
     * @param  State|null  $state  null: no workspace (system work)
     * @param  array<string, Rule>  $rules
     * @param  array<string, Decision>  $memo  decisions made so far in this pass (needs are shared)
     */
    public static function resolve(string $feature, ?string $workspaceId, ?array $state, array $rules, array &$memo, ?int $now = null): Decision
    {
        if (isset($memo[$feature])) {
            return $memo[$feature];
        }
        $memo[$feature] = new Decision(false, Decision::NEEDS, $feature); // a cycle (never declared: DependenciesTest) resolves to off
        $now ??= Registry::now();
        $rule = $rules[$feature] ?? null;
        $decision = self::base($feature, $workspaceId, $state, $rule, $now);
        if ($decision->on) {
            // a rule that only labels, pauses or picks (state "default") decides nothing: its feature behaves as today
            $managed = $rule !== null && $rule->state !== Rule::STATE_DEFAULT;
            foreach (Dependencies::needs($feature) as $need) {
                $needed = self::resolve($need, $workspaceId, $state, $rules, $memo, $now);
                if (! $needed->on && ($managed || $needed->byRule())) {
                    $decision = $decision->withNeed($need);
                    break;
                }
            }
        }

        return $memo[$feature] = $decision;
    }

    /** @param  State|null  $state */
    private static function base(string $feature, ?string $workspaceId, ?array $state, ?Rule $rule, int $now): Decision
    {
        if ($rule !== null && $rule->stoppedForEveryone()) {
            return new Decision(false, Decision::EMERGENCY, null, self::date($rule->emergencyAt));
        }
        if ($state !== null) {
            $override = $state['overrides'][$feature] ?? null;
            if ($override !== null && ($override['ends_at'] === null || $override['ends_at'] > $now)) {
                return new Decision($override['enabled'], Decision::OVERRIDE, null, self::date($override['updated_at']));
            }
            if ($state['sandbox']) {
                return new Decision(true, Decision::LAB);
            }
        }
        if ($rule === null || $rule->state === Rule::STATE_DEFAULT) {
            return new Decision(self::byConfig($feature, $workspaceId), Decision::DEFAULT, null, self::date($rule?->changedAt));
        }
        $since = self::date($rule->changedAt);
        if ($rule->state === Rule::STATE_OFF) {
            return new Decision(false, Decision::OFF, null, $since);
        }
        if ($state !== null && array_key_exists($feature, $state['picks'])) {
            // picked customers are outside the steps, on any plan
            return new Decision(true, Decision::PICKED, null, self::date(max($rule->changedAt ?? 0, $state['picks'][$feature] ?? 0) ?: null));
        }
        if ($workspaceId === null) {
            // system work outside a workspace: on once everyone has it, as config 'all' answers
            return $rule->state === Rule::STATE_EVERYONE && $rule->percent >= 100
                ? new Decision(true, Decision::EVERYONE, null, $since)
                : new Decision(false, Decision::NOT_PICKED, null, $since);
        }
        if ($rule->state === Rule::STATE_PICKED) {
            return new Decision(false, Decision::NOT_PICKED, null, $since);
        }
        $rollout = static fn (string $rule_, ?string $detail): Decision => Rollout::in($feature, $workspaceId, $rule->percent)
            ? new Decision(true, $rule_, $detail, $since)
            : new Decision(false, Decision::WAITING, (string) $rule->percent, $since);
        if ($rule->state === Rule::STATE_EVERYONE) {
            return $rollout(Decision::EVERYONE, null);
        }
        $plan = self::planNow($state['plan'] ?? null, $now);

        return $plan !== null && in_array($plan, $rule->plans, true)
            ? $rollout(Decision::PLAN, $plan)
            : new Decision(false, Decision::NOT_IN_PLAN, $plan, $since);
    }

    /** @param  Plan|null  $plan */
    public static function planNow(?array $plan, ?int $now = null): ?string
    {
        if ($plan === null) {
            return null;
        }
        if ($plan['until'] !== null && (Registry::ts($plan['until']) ?? 0) <= ($now ?? Registry::now())) {
            return null; // the trial ended (nothing was written: evaluated when read)
        }

        return $plan['plan'];
    }

    /** What the config alone says (the default staff see next to an override). */
    public static function byConfig(string $feature, ?string $workspaceId): bool
    {
        $setting = trim((string) config("trik.features.{$feature}", 'none'));

        return match ($setting) {
            'all' => true,
            'none', '' => false,
            default => $workspaceId !== null && in_array($workspaceId, array_map('trim', explode(',', $setting)), true),
        };
    }

    /** @return State */
    public static function state(string $workspaceId): array
    {
        $key = self::NAME.':'.$workspaceId;
        $memo = Memo::get($key);
        if ($memo !== null) {
            /** @var State $memo */
            return $memo;
        }
        $epoch = Memo::epoch();
        try {
            /** @var State $state */
            $state = Generational::remember(self::NAME, $workspaceId, self::TTL, static fn (): array => self::load($workspaceId));
            if (! ($state['plan_checked'] ?? true) && Registry::soldByPlan()) {
                // cached before any feature was sold by plan: loaded again, with the plan, once for everyone
                $state = self::load($workspaceId);
                self::refresh($workspaceId);
            }
        } catch (PlanUnavailable $e) {
            // the plan is on the workspace's shard: when it can't be read, features not sold by plan answer as always,
            // those sold by plan are off, and nothing is cached beyond this request
            report($e);
            $state = $e->state;
        }
        Memo::put($key, $state, $epoch);

        return $state;
    }

    /**
     * @return State
     *
     * @throws PlanUnavailable when only the plan can't be read (with the rest of the state)
     */
    public static function load(string $workspaceId): array
    {
        // one statement (this runs on the first request after any change, inside other modules' query budgets)
        $row = Catalog::selectOne(<<<'SQL'
            select (select w.sandbox from workspaces w where w.id = ?) as sandbox,
                (select json_agg(json_build_object('feature', f.feature, 'enabled', f.enabled,
                    'ends_at', floor(extract(epoch from f.ends_at))::bigint, 'updated_at', floor(extract(epoch from f.updated_at))::bigint))
                    from workspace_features f where f.workspace_id = ?) as overrides,
                (select json_agg(json_build_object('feature', p.feature, 'added_at', floor(extract(epoch from p.added_at))::bigint))
                    from platform_feature_picks p where p.workspace_id = ?) as picks
            SQL, [$workspaceId, $workspaceId, $workspaceId]);
        $overrides = [];
        foreach (Registry::rows($row->overrides ?? null) as $o) {
            $overrides[(string) $o['feature']] = ['enabled' => (bool) $o['enabled'], 'ends_at' => Registry::int($o['ends_at']), 'updated_at' => Registry::int($o['updated_at'])];
        }
        $picks = [];
        foreach (Registry::rows($row->picks ?? null) as $p) {
            $picks[(string) $p['feature']] = Registry::int($p['added_at']);
        }

        $state = ['sandbox' => (bool) ($row->sandbox ?? false), 'overrides' => $overrides, 'picks' => $picks, 'plan' => null, 'plan_checked' => true];
        if (! Registry::soldByPlan()) {
            // nothing is sold by plan: no need to ask the shard (state() loads again once something is)
            return [...$state, 'plan_checked' => false];
        }
        try {
            $state['plan'] = app(WorkspacePlans::class)->of($workspaceId);
        } catch (Throwable $e) {
            throw new PlanUnavailable($state, $e);
        }

        return $state;
    }

    /** A new generation, reported (not thrown) when the cache is down: for a read, or after a change is settled. */
    private static function refresh(string $workspaceId): void
    {
        try {
            Generational::bump(self::NAME, $workspaceId);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Call in the transaction that changes a workspace's overrides, picks or sandbox flag (bumps again after commit). */
    public static function invalidate(string $workspaceId): void
    {
        Memo::forgetAround(self::NAME.':'.$workspaceId);
        Generational::invalidate(self::NAME, $workspaceId);
        Generational::invalidate(self::PREVIOUS_NAME, $workspaceId);
        Live::changed($workspaceId, 'features');
    }

    /**
     * The workspace's plan changed (Billing, in its shard transaction): a new generation now, and again once that
     * transaction commits or rolls back (a read inside it may have cached a plan that was never saved).
     */
    public static function invalidatePlan(string $workspaceId): void
    {
        Memo::forget(self::NAME.':'.$workspaceId);
        Generational::bump(self::NAME, $workspaceId);
        $again = static function () use ($workspaceId): void {
            Memo::forget(self::NAME.':'.$workspaceId);
            self::refresh($workspaceId);
        };
        $connection = DB::connection()->getName();
        $transaction = app('db.transactions')->callbackApplicableTransactions()
            ->last(static fn ($t): bool => $t->connection === $connection);
        if ($transaction === null) {
            Live::changed($workspaceId, 'features');

            return;
        }
        $transaction->addCallback($again);
        $transaction->addCallbackForRollback($again);
        Live::changed($workspaceId, 'features');
    }

    /** The name callers used before generations: the same as invalidate(). */
    public static function forget(string $workspaceId): void
    {
        self::invalidate($workspaceId);
    }

    private static function date(?int $timestamp): ?string
    {
        return $timestamp === null ? null : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
