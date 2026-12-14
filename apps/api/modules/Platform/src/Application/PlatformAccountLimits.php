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
 * for 5 minutes as key => value, under a **generation**: `limits:{scope}:{id}:{gen}`, where `limits:gen:{scope}:{id}`
 * is bumped by every change (LimitOverrides), in the write's transaction and again after it commits. A reader reads
 * the generation first, so a read that loaded the catalog before a change committed can only refill the cache under
 * a generation nobody reads any more: every Octane worker sees a change at once, and an old value can't come back.
 * (Plain forget-on-change can't promise that: a slow reader puts the old value back after the forget.)
 * The default is never cached: a config change applies on the next deploy.
 *
 * Redis down: reported, then the catalog is read directly (never the config default: an account whose limit was
 * lowered for abuse must not get it back while the cache is out). Catalog down: the error propagates (5xx).
 * Bound, not a singleton: no state between requests (Octane).
 */
final class PlatformAccountLimits implements AccountLimits
{
    private const int TTL = 300;

    /** The generation key lives longer than any entry; when it expires (or is evicted) it restarts at random. */
    private const int GENERATION_TTL = 86400;

    public function value(Limit $limit, string $subjectId): int
    {
        return $this->overrides($limit->scope(), $subjectId)[$limit->value] ?? $limit->default();
    }

    /** @return array<string, int> the subject's overrides, key => value */
    public function overrides(LimitScope $scope, string $subjectId): array
    {
        try {
            // the generation first: what is loaded below is at least as new as this generation
            $key = self::cacheKey($scope, $subjectId, self::generation($scope, $subjectId));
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

    /**
     * Call when a subject's overrides change: in the write's transaction (a failure rolls the change back) and again
     * after it commits (a read that started between the two must not be cached under the generation readers use next).
     */
    public static function invalidate(LimitScope $scope, string $subjectId): void
    {
        $key = self::generationKey($scope, $subjectId);
        Cache::add($key, self::randomStart(), self::GENERATION_TTL);
        Cache::increment($key);
    }

    public static function cacheKey(LimitScope $scope, string $subjectId, int $generation): string
    {
        return "limits:{$scope->value}:{$subjectId}:{$generation}";
    }

    public static function generationKey(LimitScope $scope, string $subjectId): string
    {
        return "limits:gen:{$scope->value}:{$subjectId}";
    }

    public static function column(LimitScope $scope): string
    {
        return $scope === LimitScope::Workspace ? 'workspace_id' : 'organization_id';
    }

    private static function generation(LimitScope $scope, string $subjectId): int
    {
        $key = self::generationKey($scope, $subjectId);
        $generation = Cache::get($key);
        if ($generation === null) {
            // first read, or the key expired: a random start, so an entry left under an earlier run of generations
            // is never read back (atomic: a concurrent reader or writer that got there first wins)
            $start = self::randomStart();
            $generation = Cache::add($key, $start, self::GENERATION_TTL) ? $start : Cache::get($key);
        }

        return (int) $generation;
    }

    private static function randomStart(): int
    {
        return random_int(1, 2 ** 52);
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
