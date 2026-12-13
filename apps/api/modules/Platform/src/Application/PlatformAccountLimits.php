<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Limits\AccountLimits;
use App\Support\Limits\Limit;
use App\Support\Limits\LimitScope;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Per-account limits (#424): the override staff set in Trik HQ (`platform_limit_overrides`), else config
 * `trik.limits.<key>.default`. One workspace's or organization's overrides are cached in the shared cache (Redis)
 * for 5 minutes as key => value and forgotten on every change (LimitOverrides), so every Octane worker sees a change
 * at once. The default is never cached: a config change applies on the next deploy.
 *
 * Redis down: reported, then the catalog is read directly (never the config default: an account whose limit was
 * lowered for abuse must not get it back while the cache is out). Catalog down: the error propagates (5xx).
 * Bound, not a singleton: no state between requests (Octane).
 */
final class PlatformAccountLimits implements AccountLimits
{
    private const int TTL = 300;

    public function value(Limit $limit, string $subjectId): int
    {
        return $this->overrides($limit->scope(), $subjectId)[$limit->value] ?? $limit->default();
    }

    /** @return array<string, int> the subject's overrides, key => value */
    public function overrides(LimitScope $scope, string $subjectId): array
    {
        $key = self::cacheKey($scope, $subjectId);
        try {
            $cached = Cache::get($key);
        } catch (Throwable $e) {
            report($e);

            return self::load($scope, $subjectId);
        }
        if (is_array($cached)) {
            /** @var array<string, int> $cached */
            return $cached;
        }

        $fresh = self::load($scope, $subjectId);
        try {
            Cache::put($key, $fresh, self::TTL);
        } catch (Throwable $e) {
            report($e);
        }

        return $fresh;
    }

    /** Call after changing a subject's overrides (in the write's transaction, and again after it commits). */
    public static function forget(LimitScope $scope, string $subjectId): void
    {
        Cache::forget(self::cacheKey($scope, $subjectId));
    }

    public static function cacheKey(LimitScope $scope, string $subjectId): string
    {
        return "limits:{$scope->value}:{$subjectId}";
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

    public static function column(LimitScope $scope): string
    {
        return $scope === LimitScope::Workspace ? 'workspace_id' : 'organization_id';
    }
}
