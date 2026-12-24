<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Features;

use App\Support\Features\Features;
use App\Support\Features\Registry;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Modules\Platform\Application\PlatformAudit;

/**
 * Before going back to a release that doesn't know feature flags v2 (v1.7.0): it answers from stored overrides, the lab
 * and config only, so a feature that a rule, an emergency off, a need or an override's end keeps off would come back on.
 * For each workspace and feature where that would happen this stores an override off, which that release obeys. The
 * override has an end, which that release ignores and this one keeps to, so once this release is back it goes by itself.
 *
 * Also `ad_spend` where it stays on: v1.7.0 takes every PROFIT_AD_SPEND_DRIVER but `live` for the fake source, so a real
 * shop that has it would see invented spend (this release's production default is `none`).
 */
final class RollbackGuard
{
    public const string REASON = 'Rollback guard: off by a rule the previous release does not know';

    private const int HOURS = 24;

    public function __construct(private readonly FeaturePopulation $population, private readonly PlatformAudit $audit) {}

    /** @return array{features: array<string, int>, invented: int, ending: int} workspaces to guard per feature, how many of them only for invented ad spend, and overrides on that have an end */
    public function run(bool $apply): array
    {
        $now = Registry::now();
        $rules = Registry::rules($now);
        $counts = [];
        $ending = 0;
        $invented = 0;
        $fakeSpend = config('profit.ad_spend_driver') !== 'live';
        foreach ($this->population->load(withLab: true) as $workspaceId => $state) {
            $guard = [];
            $memo = [];
            foreach (Features::known() as $feature) {
                $override = $state['overrides'][$feature] ?? null;
                $previous = $override['enabled'] ?? ($state['sandbox'] || Features::byConfig($feature, $workspaceId));
                $on = Features::resolve($feature, $workspaceId, $state, $rules, $memo, $now)->on;
                $invents = $feature === 'ad_spend' && $fakeSpend && $previous && $on && ! $state['sandbox']; // the lab's is always the fake one
                if ($invents) {
                    $invented++;
                }
                if ($previous && (! $on || $invents)) {
                    $guard[] = $feature;
                    $counts[$feature] = ($counts[$feature] ?? 0) + 1;
                } elseif ($on && $override !== null && $override['enabled'] && $override['ends_at'] !== null) {
                    $ending++;
                }
            }
            if ($apply && $guard !== []) {
                $this->store($workspaceId, $guard, array_values(array_filter($guard, static fn (string $f): bool => $state['overrides'][$f]['enabled'] ?? false)));
            }
        }
        ksort($counts);

        return ['features' => $counts, 'invented' => $invented, 'ending' => $ending];
    }

    /** Removes what the guard stored (this release is back, or the rollback was called off). */
    public function clear(): int
    {
        $removed = 0;
        foreach (Catalog::table('workspace_features')->where('reason', self::REASON)->distinct()->pluck('workspace_id') as $workspaceId) {
            $removed += Catalog::transaction(function () use ($workspaceId): int {
                $count = Catalog::table('workspace_features')->where('workspace_id', $workspaceId)->where('reason', self::REASON)->delete();
                Features::invalidate((string) $workspaceId);

                return $count;
            });
        }

        return $removed;
    }

    /**
     * @param  list<string>  $features
     * @param  list<string>  $replaced  overrides on that the guard replaces (kept in the audit entry, to put back by hand)
     */
    private function store(string $workspaceId, array $features, array $replaced): void
    {
        Catalog::transaction(function () use ($workspaceId, $features, $replaced): void {
            Catalog::table('workspace_features')->upsert(
                array_map(static fn (string $feature): array => ['workspace_id' => $workspaceId, 'feature' => $feature, 'enabled' => false,
                    'reason' => self::REASON, 'ends_at' => CarbonImmutable::now()->addHours(self::HOURS), 'updated_by' => null, 'updated_at' => now()], $features),
                ['workspace_id', 'feature'], ['enabled', 'reason', 'ends_at', 'updated_by', 'updated_at'],
            );
            Features::invalidate($workspaceId);
            $this->audit->record('features.rollback_guard', 'system', ['workspace', $workspaceId], $workspaceId, null, self::REASON, ['features' => $features, 'overrides_replaced' => $replaced]);
        });
    }
}
