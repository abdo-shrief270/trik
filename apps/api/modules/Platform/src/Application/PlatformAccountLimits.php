<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Billing\BillingGate;
use App\Support\Cache\Generational;
use App\Support\Limits\AccountLimits;
use App\Support\Limits\Limit;
use App\Support\Limits\LimitScope;
use App\Support\Sharding\Catalog;

/**
 * Per-account limits (#424): the override staff set in Trik HQ (`platform_limit_overrides`), else the plan's value (the
 * daily broadcast limit: BillingGate, where billing is on), else config `trik.limits.<key>.default`. One workspace's or organization's overrides are cached in the shared cache (Redis)
 * for 5 minutes as key => value, under a **generation**: `limits:{scope}:{id}:{gen}`, where `limits:gen:{scope}:{id}`
 * is bumped by every change (LimitOverrides), in the write's transaction and again after it commits. A reader reads
 * the generation first, so a read that loaded the catalog before a change committed can only refill the cache under
 * a generation nobody reads any more: every Octane worker sees a change at once, and an old value can't come back.
 * (Plain forget-on-change can't promise that: a slow reader puts the old value back after the forget.) The mechanism
 * is App\Support\Cache\Generational, shared with the other cached security state.
 * The default is never cached: a config change applies on the next deploy.
 *
 * Redis down: reported, then the catalog is read directly (never the config default: an account whose limit was
 * lowered for abuse must not get it back while the cache is out). Catalog down: the error propagates (5xx).
 * Bound, not a singleton: no state between requests (Octane).
 */
final class PlatformAccountLimits implements AccountLimits
{
    private const string NAME = 'limits';

    private const int TTL = 300;

    public function value(Limit $limit, string $subjectId): int
    {
        return $this->explain($limit, $subjectId)['value'];
    }

    public function explain(Limit $limit, string $subjectId): array
    {
        $override = $this->overrides($limit->scope(), $subjectId)[$limit->value] ?? null;
        if ($override !== null) {
            return ['value' => $override, 'source' => 'override', 'plan' => null];
        }

        return self::baseline($limit, $subjectId);
    }

    /**
     * What applies without an override: the plan's daily broadcast limit (Billing, where it is on for the workspace),
     * else the config default.
     *
     * @return array{value: int, source: 'plan'|'default', plan: string|null}
     */
    public static function baseline(Limit $limit, string $subjectId): array
    {
        if ($limit === Limit::BroadcastDailyCap) {
            $plan = app(BillingGate::class)->planBroadcastLimit($subjectId);
            if ($plan !== null) {
                return ['value' => $plan['limit'], 'source' => 'plan', 'plan' => $plan['plan']];
            }
        }

        return ['value' => $limit->default(), 'source' => 'default', 'plan' => null];
    }

    /** @return array<string, int> the subject's overrides, key => value */
    public function overrides(LimitScope $scope, string $subjectId): array
    {
        /** @var array<string, int> */
        return Generational::remember(self::NAME, self::subject($scope, $subjectId), self::TTL, fn (): array => self::load($scope, $subjectId));
    }

    /**
     * Call in the transaction that changes a subject's overrides: a new generation now (a failure rolls the change back)
     * and again after it commits (a read that started between the two must not be cached under the generation readers
     * use next) or rolls back (Generational::invalidate).
     */
    public static function invalidate(LimitScope $scope, string $subjectId): void
    {
        Generational::invalidate(self::NAME, self::subject($scope, $subjectId));
    }

    public static function cacheKey(LimitScope $scope, string $subjectId, int $generation): string
    {
        return Generational::dataKey(self::NAME, self::subject($scope, $subjectId), $generation);
    }

    public static function generationKey(LimitScope $scope, string $subjectId): string
    {
        return Generational::generationKey(self::NAME, self::subject($scope, $subjectId));
    }

    public static function column(LimitScope $scope): string
    {
        return $scope === LimitScope::Workspace ? 'workspace_id' : 'organization_id';
    }

    private static function subject(LimitScope $scope, string $subjectId): string
    {
        return "{$scope->value}:{$subjectId}";
    }

    /** @return array<string, int> */
    private static function load(LimitScope $scope, string $subjectId): array
    {
        $overrides = [];
        foreach (Catalog::table('platform_limit_overrides')->where(self::column($scope), $subjectId)->get(['key', 'value']) as $row) {
            $overrides[(string) $row->key] = (int) $row->value;
        }

        return $overrides;
    }
}
