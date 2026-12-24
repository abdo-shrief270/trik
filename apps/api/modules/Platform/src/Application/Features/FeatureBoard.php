<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Features;

use App\Support\Features\Dependencies;
use App\Support\Features\Features;
use App\Support\Features\Registry;
use App\Support\Features\Rule;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Modules\Billing\Application\Plans;

/**
 * Trik HQ's views of feature flags v2 (FLAGS.md, "HQ"): the list and one feature with the result and why, customers per
 * rule, the plan matrix (features and the plans' existing limits) and the release calendar. Counts come from
 * FeaturePopulation (the resolver itself, over every workspace; lab workspaces left out). Metadata only: workspace ids
 * and names, never anything inside a workspace.
 */
final class FeatureBoard
{
    public function __construct(private readonly FeaturePopulation $population, private readonly Plans $plans) {}

    /** @return array{features: list<array<string, mixed>>, workspaces: int, releases_paused_at: string|null} */
    public function list(): array
    {
        $now = Registry::now();
        $rules = Registry::rules($now);
        $states = $this->population->load();
        $tally = FeaturePopulation::tally(FeaturePopulation::decide($states, $rules, $now, Features::known()));
        $raw = Registry::raw();
        $versions = FeatureVersions::all();

        $features = [];
        foreach (Features::known() as $feature) {
            $features[] = [...$this->present($feature, $rules[$feature] ?? null), 'version' => $versions[$feature] ?? FeatureVersions::NONE, 'on' => $tally[$feature]['on'] ?? 0];
        }

        return ['features' => $features, 'workspaces' => count($states), 'releases_paused_at' => self::date($raw['releases_paused_at'])];
    }

    /** @return array<string, mixed> */
    public function show(string $feature): array
    {
        $version = FeatureVersions::all()[$feature] ?? FeatureVersions::NONE; // read first: a change meanwhile makes it old, never too new
        $now = Registry::now();
        $rules = Registry::rules($now);
        $states = $this->population->load();
        $tally = FeaturePopulation::tally(FeaturePopulation::decide($states, $rules, $now, Features::known()));
        $raw = Registry::raw();
        $row = Catalog::table('platform_feature_rules')->where('feature', $feature)->first(['paused_reason', 'emergency_reason', 'emergency_by']);
        $holds = array_filter([$raw['rules'][$feature]['paused_at'] ?? null, $raw['releases_paused_at']], static fn (?int $t): bool => $t !== null);
        $hold = $holds === [] ? null : min($holds);

        $changes = Catalog::table('platform_feature_changes')->where('feature', $feature)->orderBy('at')->orderBy('created_at')->limit(200)
            ->get(['id', 'at', 'scheduled', 'state', 'plans', 'percent', 'status', 'reason', 'created_by', 'created_at', 'noted_at'])
            ->map(static function (object $c) use ($now, $hold): array {
                $at = (int) Registry::ts($c->at);
                $held = (bool) $c->scheduled && $hold !== null && $at > $hold;
                $plans = $c->plans !== null ? json_decode((string) $c->plans, true) : null;

                return [
                    'id' => (string) $c->id, 'at' => self::date($at), 'scheduled' => (bool) $c->scheduled,
                    'state' => $c->state, 'plans' => is_array($plans) ? $plans : null, 'percent' => $c->percent !== null ? (int) $c->percent : null,
                    'status' => $c->status === 'cancelled' ? 'cancelled' : ($held ? 'held' : ($at <= $now ? 'done' : 'scheduled')),
                    'reason' => (string) $c->reason, 'created_by' => $c->created_by, 'created_at' => self::date(Registry::ts($c->created_at)),
                ];
            })->all();

        $picks = Catalog::table('platform_feature_picks as p')->join('workspaces as w', 'w.id', '=', 'p.workspace_id')
            ->where('p.feature', $feature)->orderBy('p.added_at')
            ->get(['p.workspace_id', 'w.name', 'w.sandbox', 'p.reason', 'p.added_at'])
            ->map(static fn (object $p): array => ['workspace_id' => (string) $p->workspace_id, 'name' => (string) $p->name, 'lab' => (bool) $p->sandbox, 'reason' => (string) $p->reason, 'added_at' => self::date(Registry::ts($p->added_at))])
            ->all();

        $history = Catalog::table('platform_audit_events')->where('target_type', 'feature')->where('target_id', $feature)
            ->where('action', 'like', 'features.%')->orderByDesc('at')->limit(50)
            ->get(['at', 'actor', 'action', 'reason', 'workspace_id'])
            ->map(static fn (object $e): array => ['at' => self::date(Registry::ts($e->at)), 'actor' => (string) $e->actor, 'action' => (string) $e->action, 'reason' => $e->reason, 'workspace_id' => $e->workspace_id])
            ->all();

        return [
            ...$this->present($feature, $rules[$feature] ?? null),
            'version' => $version,
            'on' => $tally[$feature]['on'] ?? 0,
            'workspaces' => count($states),
            'by_rule' => (object) ($tally[$feature]['rules'] ?? []),
            'paused_reason' => $row?->paused_reason,
            'emergency_reason' => $row?->emergency_reason,
            'needs_detail' => array_map(fn (string $f): array => ['feature' => $f, 'state' => isset($rules[$f]) ? $rules[$f]->state : Rule::STATE_DEFAULT, 'on' => $tally[$f]['on'] ?? 0], Dependencies::needs($feature)),
            'needed_by_detail' => array_map(fn (string $f): array => ['feature' => $f, 'state' => isset($rules[$f]) ? $rules[$f]->state : Rule::STATE_DEFAULT, 'on' => $tally[$f]['on'] ?? 0], Dependencies::neededBy($feature)),
            'changes' => $changes,
            'picks' => $picks,
            'history' => $history,
        ];
    }

    /**
     * The release calendar: every change between two dates, and the emergency offs.
     *
     * @return array{from: string, to: string, releases_paused_at: string|null, releases: list<array<string, mixed>>, stopped: list<array{feature: string, at: string|null}>}
     */
    public function releases(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $raw = Registry::raw();
        $now = Registry::now();
        $releases = Catalog::table('platform_feature_changes')->where('at', '>=', $from)->where('at', '<', $to)->orderBy('at')->limit(1000)
            ->get(['id', 'feature', 'at', 'scheduled', 'state', 'plans', 'percent', 'status', 'reason', 'created_by'])
            ->map(static function (object $c) use ($raw, $now): array {
                $at = (int) Registry::ts($c->at);
                $holds = array_filter([$raw['rules'][(string) $c->feature]['paused_at'] ?? null, $raw['releases_paused_at']], static fn (?int $t): bool => $t !== null);
                $held = (bool) $c->scheduled && $holds !== [] && $at > min($holds);
                $plans = $c->plans !== null ? json_decode((string) $c->plans, true) : null;

                return [
                    'id' => (string) $c->id, 'feature' => (string) $c->feature, 'at' => self::date($at), 'scheduled' => (bool) $c->scheduled,
                    'state' => $c->state, 'plans' => is_array($plans) ? $plans : null, 'percent' => $c->percent !== null ? (int) $c->percent : null,
                    'status' => $c->status === 'cancelled' ? 'cancelled' : ($held ? 'held' : ($at <= $now ? 'done' : 'scheduled')),
                    'stage' => $raw['rules'][(string) $c->feature]['stage'] ?? null, 'reason' => (string) $c->reason, 'created_by' => $c->created_by,
                ];
            })->values()->all();
        $stopped = [];
        foreach ($raw['rules'] as $feature => $row) {
            if ($row['emergency_at'] !== null) {
                $stopped[] = ['feature' => $feature, 'at' => self::date($row['emergency_at'])];
            }
        }

        return ['from' => $from->toIso8601ZuluString(), 'to' => $to->toIso8601ZuluString(), 'releases_paused_at' => self::date($raw['releases_paused_at']), 'releases' => array_values($releases), 'stopped' => $stopped];
    }

    /**
     * The plan matrix: the plans (with their workspaces and existing limits) and, for each feature sold by plan, the
     * plans that include it. Features on for everyone or not sold by plan are listed apart.
     *
     * @return array<string, mixed>
     */
    public function plans(): array
    {
        $states = $this->population->load();
        $counts = [];
        foreach ($states as $state) {
            $plan = Features::planNow($state['plan']);
            if ($plan !== null) {
                $counts[$plan] = ($counts[$plan] ?? 0) + 1;
            }
        }
        $plans = [['key' => 'trial', 'name' => 'Trial', 'name_ar' => 'الفترة التجريبية', 'workspaces' => $counts['trial'] ?? 0, 'limits' => null]];
        $catalogue = $this->plans->all();
        usort($catalogue, static fn ($a, $b): int => [$a->monthlyPrice, $a->key] <=> [$b->monthlyPrice, $b->key]);
        foreach ($catalogue as $p) {
            $plans[] = ['key' => $p->key, 'name' => $p->name, 'name_ar' => $p->nameAr, 'workspaces' => $counts[$p->key] ?? 0, 'active' => $p->active, 'limits' => [
                'included_orders' => $p->includedOrders, 'seats' => $p->seats, 'numbers' => $p->numbers, 'daily_broadcast_limit' => $p->dailyBroadcastLimit,
            ]];
        }

        $versions = FeatureVersions::all();
        $rules = Registry::rules();
        $byPlan = [];
        $everyone = [];
        $notSold = [];
        foreach (Features::known() as $feature) {
            $rule = $rules[$feature] ?? null;
            $state = $rule->state ?? Rule::STATE_DEFAULT;
            if ($state === Rule::STATE_PLANS && $rule !== null) {
                $byPlan[] = ['feature' => $feature, 'plans' => $rule->plans, 'percent' => $rule->percent, 'needs' => Dependencies::needs($feature), 'version' => $versions[$feature] ?? FeatureVersions::NONE];
            } elseif ($state === Rule::STATE_EVERYONE || ($state === Rule::STATE_DEFAULT && Features::byConfig($feature, null))) {
                $everyone[] = $feature;
            } else {
                $notSold[] = $feature;
            }
        }

        return ['plans' => $plans, 'features' => $byPlan, 'everyone' => $everyone, 'not_sold' => $notSold];
    }

    /** @return array<string, mixed> one feature's rule as staff see it */
    private function present(string $feature, ?Rule $rule): array
    {
        return [
            'feature' => $feature,
            'managed' => $rule !== null,
            'state' => $rule->state ?? Rule::STATE_DEFAULT,
            'config' => (string) config("trik.features.{$feature}", 'none') === 'all' ? 'all' : ((string) config("trik.features.{$feature}", 'none') === 'none' ? 'none' : 'list'),
            'plans' => $rule->plans ?? [],
            'percent' => $rule->percent ?? 100,
            'stage' => $rule?->stage,
            'seller_view' => $rule->sellerView ?? 'hidden',
            'expected_at' => self::date($rule?->expectedAt),
            'paused_at' => self::date($rule?->pausedAt),
            'emergency_at' => self::date($rule?->emergencyAt),
            'next_change' => $rule?->next !== null ? ['id' => $rule->next['id'], 'at' => self::date($rule->next['at']), 'held' => $rule->next['held']] : null,
            'needs' => Dependencies::needs($feature),
            'needed_by' => Dependencies::neededBy($feature),
        ];
    }

    private static function date(?int $timestamp): ?string
    {
        return $timestamp === null ? null : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
