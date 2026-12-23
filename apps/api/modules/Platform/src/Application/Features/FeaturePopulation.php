<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Features;

use App\Support\Features\Decision;
use App\Support\Features\Features;
use App\Support\Features\Registry;
use App\Support\Features\Rule;
use App\Support\Features\WorkspacePlans;
use App\Support\Sharding\Catalog;

/**
 * Every workspace's feature state at once, for Trik HQ's counts and previews (feature flags v2): the same inputs the
 * resolver reads for one workspace (overrides, picks, plan), loaded in a few queries (the plans from every shard's
 * definer function), then resolved in PHP with Features::resolve(), so a count can never disagree with the gate. Lab
 * workspaces are left out of every figure. Measured: about 45 features × 10,000 workspaces in well under a second.
 *
 * @phpstan-import-type State from Features
 */
final class FeaturePopulation
{
    public function __construct(private readonly WorkspacePlans $plans) {}

    /** @return array<string, State> workspace id => its state (lab workspaces left out, unless asked for) */
    public function load(bool $withLab = false): array
    {
        $states = [];
        foreach (Catalog::table('workspaces')->when(! $withLab, static fn ($q) => $q->where('sandbox', false))->get(['id', 'sandbox']) as $ws) {
            $states[(string) $ws->id] = ['sandbox' => (bool) $ws->sandbox, 'overrides' => [], 'picks' => [], 'plan' => null];
        }
        foreach (Catalog::table('workspace_features')->get(['workspace_id', 'feature', 'enabled', 'ends_at', 'updated_at']) as $row) {
            if (isset($states[(string) $row->workspace_id])) {
                $states[(string) $row->workspace_id]['overrides'][(string) $row->feature] = [
                    'enabled' => (bool) $row->enabled,
                    'ends_at' => self::ts($row->ends_at),
                    'updated_at' => self::ts($row->updated_at),
                ];
            }
        }
        foreach (Catalog::table('platform_feature_picks')->get(['workspace_id', 'feature', 'added_at']) as $row) {
            if (isset($states[(string) $row->workspace_id])) {
                $states[(string) $row->workspace_id]['picks'][(string) $row->feature] = self::ts($row->added_at);
            }
        }
        foreach ($this->plans->all() as $workspaceId => $plan) {
            if (isset($states[$workspaceId])) {
                $states[$workspaceId]['plan'] = $plan;
            }
        }

        return $states;
    }

    /**
     * Each feature decided for each workspace.
     *
     * @param  array<string, State>  $states
     * @param  array<string, Rule>  $rules
     * @param  list<string>  $features
     * @return array<string, array<string, Decision>> workspace => feature => decision
     */
    public static function decide(array $states, array $rules, int $now, array $features): array
    {
        $out = [];
        foreach ($states as $workspaceId => $state) {
            $memo = [];
            foreach ($features as $feature) {
                $out[$workspaceId][$feature] = Features::resolve($feature, $workspaceId, $state, $rules, $memo, $now);
            }
        }

        return $out;
    }

    /**
     * How many workspaces have each feature, and how many each rule decided.
     *
     * @param  array<string, array<string, Decision>>  $decisions
     * @return array<string, array{on: int, rules: array<string, int>}>
     */
    public static function tally(array $decisions): array
    {
        $tally = [];
        foreach ($decisions as $features) {
            foreach ($features as $feature => $decision) {
                $tally[$feature] ??= ['on' => 0, 'rules' => []];
                $tally[$feature]['on'] += $decision->on ? 1 : 0;
                $tally[$feature]['rules'][$decision->rule] = ($tally[$feature]['rules'][$decision->rule] ?? 0) + 1;
            }
        }

        return $tally;
    }

    /**
     * What a change does: per feature, how many workspaces it turns on and off (only features it changes).
     *
     * @param  array<string, array<string, Decision>>  $before
     * @param  array<string, array<string, Decision>>  $after
     * @return array<string, array{turns_on: int, turns_off: int}>
     */
    public static function diff(array $before, array $after): array
    {
        $diff = [];
        foreach ($after as $workspaceId => $features) {
            foreach ($features as $feature => $decision) {
                $was = isset($before[$workspaceId][$feature]) && $before[$workspaceId][$feature]->on;
                if ($was === $decision->on) {
                    continue;
                }
                $diff[$feature] ??= ['turns_on' => 0, 'turns_off' => 0];
                $diff[$feature][$decision->on ? 'turns_on' : 'turns_off']++;
            }
        }
        ksort($diff);

        return $diff;
    }

    private static function ts(mixed $value): ?int
    {
        return $value === null ? null : Registry::ts($value);
    }
}
