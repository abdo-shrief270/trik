<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Middleware;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Commerce\Application\StoreApi\StoreApiKeys;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreApiKey;
use Modules\Commerce\Infrastructure\StoreRouter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The store API's authentication (#121): `Authorization: Bearer trk_live_…`. The key's SHA-256 finds the store through
 * commerce_store_by_api_key() (ids only, live keys of active stores only), then the request runs inside the store's
 * workspace. Refused: a malformed, unknown, revoked or expired key (401; repeated failures from one address are 429),
 * a key without the route's scope (403), a workspace where `commerce` or the store's connector flag is off (404) or that is
 * suspended (423), and more than the per-key and per-workspace requests a minute (429).
 *
 * Usage: `->middleware(AuthenticateStoreKey::class.':orders:write')` (no scope: any live key).
 */
final class AuthenticateStoreKey
{
    public const STORE = 'trik.store_api.store';

    public const KEY = 'trik.store_api.key';

    public function __construct(private readonly StoreRouter $router, private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $failures = 'store-api-failures:'.$request->ip();
        if (RateLimiter::tooManyAttempts($failures, (int) config('commerce.store_api.failures_per_minute', 30))) {
            throw self::tooMany(RateLimiter::availableIn($failures));
        }

        $key = (string) $request->bearerToken();
        $route = StoreApiKeys::wellFormed($key) ? $this->router->byApiKey(StoreApiKeys::hash($key)) : null;
        if ($route === null) {
            RateLimiter::hit($failures, 60);

            throw Problem::make(401, 'invalid-api-key', 'Send a valid store API key: Authorization: Bearer trk_live_…');
        }
        $workspaceId = $route['workspace_id'];
        if (! Features::enabled('commerce', $workspaceId)) {
            throw Problem::notFound();
        }
        if (WorkspaceStatus::suspended($workspaceId)) {
            throw Problem::make(423, 'workspace-suspended', 'This workspace is suspended.');
        }

        return $this->context->run($workspaceId, function () use ($request, $next, $scope, $route, $workspaceId): Response {
            $row = StoreApiKey::query()->find($route['key_id']);
            if ($row === null || ! $row->live()) {
                throw Problem::make(401, 'invalid-api-key', 'This key no longer works.');
            }
            // the store's connector must be on: commerce_custom for a custom store, commerce_woocommerce for the plugin
            $feature = Store::query()->whereKey($route['store_id'])->first(['id', 'platform'])?->platform->feature();
            if ($feature !== null && ! Features::enabled($feature, $workspaceId)) {
                throw Problem::notFound();
            }
            if ($scope !== null && ! in_array($scope, $row->scopes, true)) {
                throw Problem::forbidden('insufficient-scope', "This key doesn't have the {$scope} scope.");
            }
            foreach ([['store-api:key:'.$row->id, (int) config('commerce.store_api.requests_per_minute', 300)], ['store-api:ws:'.$workspaceId, (int) config('commerce.store_api.workspace_requests_per_minute', 600)]] as [$limiter, $max]) {
                if (RateLimiter::tooManyAttempts($limiter, $max)) {
                    throw self::tooMany(RateLimiter::availableIn($limiter));
                }
                RateLimiter::hit($limiter, 60);
            }
            // "last used", at most one write a minute per key
            DB::table('commerce_api_keys')->where('id', $row->id)
                ->where(fn ($q) => $q->whereNull('last_used_at')->orWhere('last_used_at', '<', now()->subMinute()))
                ->update(['last_used_at' => now()]);

            $request->attributes->set(self::STORE, $route['store_id']);
            $request->attributes->set(self::KEY, $row);

            return $next($request);
        });
    }

    private static function tooMany(int $seconds): Problem
    {
        return new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many requests. Slow down and retry after Retry-After seconds.', [], ['Retry-After' => (string) max(1, $seconds)]);
    }
}
