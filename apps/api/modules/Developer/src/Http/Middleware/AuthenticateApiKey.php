<?php

declare(strict_types=1);

namespace Modules\Developer\Http\Middleware;

use App\Support\Developer\ApiCaller;
use App\Support\Developer\ApiKeySecret;
use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Developer\Application\KeyCeiling;
use Modules\Developer\Application\KeyUsage;
use Modules\Developer\Infrastructure\KeyRouter;
use Modules\Developer\Infrastructure\Models\ApiKey;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public API's authentication (#286): `Authorization: Bearer trk_dev_…` (or `trk_test_…`, a sandbox key). The key's
 * SHA-256 finds the workspace through developer_key_route() (ids only, live keys only); the row is read inside the
 * workspace and its hash compared again in constant time. Refused, in this order:
 *  - a malformed, unknown, revoked or expired key: 401 `invalid-api-key` (and 30 failures a minute from one address: 429);
 *  - `developer_api` off for the workspace: 404; a suspended workspace: 423;
 *  - an address outside the key's IP allow-list: 403 `ip-not-allowed`;
 *  - a key whose maker left the workspace: 403 `key-suspended`;
 *  - a route scope the key doesn't have, or that its maker no longer holds (KeyCeiling): 403 `insufficient-scope`;
 *  - more than the key's requests a minute, the workspace's, or the key's monthly quota: 429 with Retry-After.
 * The request then runs inside the workspace with an ApiCaller (scopes, sandbox) for the controllers.
 *
 * Usage: `->middleware('api-key:orders:read')` (no scope: any live key).
 */
final class AuthenticateApiKey
{
    public function __construct(private readonly KeyRouter $router, private readonly TenantContext $context, private readonly KeyUsage $usage, private readonly KeyCeiling $ceiling) {}

    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $failures = 'developer-api-failures:'.$request->ip();
        if (RateLimiter::tooManyAttempts($failures, (int) config('developer.keys.failures_per_minute', 30))) {
            throw self::tooMany(RateLimiter::availableIn($failures), 'rate-limited');
        }

        $key = (string) $request->bearerToken();
        $route = ApiKeySecret::wellFormed($key, 'trk_dev', 'trk_test') ? $this->router->byHash(ApiKeySecret::hash($key)) : null;
        if ($route === null) {
            RateLimiter::hit($failures, 60);

            throw Problem::make(401, 'invalid-api-key', 'Send a valid API key: Authorization: Bearer trk_dev_… (or trk_test_… in the sandbox).');
        }
        $workspaceId = $route['workspace_id'];
        if (! Features::enabled('developer_api', $workspaceId)) {
            throw Problem::notFound();
        }
        if (WorkspaceStatus::suspended($workspaceId)) {
            throw Problem::make(423, 'workspace-suspended', 'This workspace is suspended.');
        }

        return $this->context->run($workspaceId, function () use ($request, $next, $scope, $route, $workspaceId, $key, $failures): Response {
            $row = ApiKey::query()->find($route['key_id']);
            if ($row === null || ! $row->live() || ! ApiKeySecret::matches($row->key_hash, $key)) {
                RateLimiter::hit($failures, 60);

                throw Problem::make(401, 'invalid-api-key', 'This key no longer works.');
            }
            if ($row->ip_allowlist !== null && $row->ip_allowlist !== [] && ! IpUtils::checkIp((string) $request->ip(), $row->ip_allowlist)) {
                throw Problem::forbidden('ip-not-allowed', 'This key only works from the addresses on its allow-list.');
            }
            // the grant ceiling, now: never more than the member who made the key can still do
            $scopes = $this->ceiling->scopes($workspaceId, $row->created_by, array_values($row->scopes));
            if ($scopes === null) {
                throw Problem::forbidden('key-suspended', 'The member who made this key is no longer in the workspace. Make a new key.');
            }
            if ($scope !== null && ! in_array($scope, $scopes, true)) {
                throw Problem::make(403, 'insufficient-scope', "This key doesn't have the {$scope} scope.", ['scope' => $scope]);
            }

            $perKey = min((int) config('developer.keys.max_per_minute', 1200), $row->rate_limit_per_minute ?? (int) config('developer.keys.requests_per_minute', 120));
            $remaining = $perKey;
            foreach ([['developer-api:key:'.$row->id, $perKey], ['developer-api:ws:'.$workspaceId, (int) config('developer.keys.workspace_requests_per_minute', 600)]] as $i => [$limiter, $max]) {
                if (RateLimiter::tooManyAttempts($limiter, $max)) {
                    throw self::tooMany(RateLimiter::availableIn($limiter), 'rate-limited', $i === 0 ? $perKey : null);
                }
                $hits = RateLimiter::hit($limiter, 60);
                if ($i === 0) {
                    $remaining = max(0, $perKey - $hits);
                }
            }
            $month = $this->usage->hit($row->id);
            if ($row->monthly_quota !== null && $month > $row->monthly_quota) {
                throw self::tooMany((int) now()->utc()->endOfMonth()->diffInSeconds(now(), true) + 1, 'monthly-quota-exceeded');
            }
            // "last used" and the stored usage, at most one write a minute per key
            $touched = DB::table('developer_api_keys')->where('id', $row->id)
                ->where(fn ($q) => $q->whereNull('last_used_at')->orWhere('last_used_at', '<', now()->subMinute()))
                ->update(['last_used_at' => now(), 'last_used_ip' => $request->ip()]);
            if ($touched > 0) {
                $this->usage->persist($workspaceId, $row->id, $month);
            }

            $request->attributes->set(ApiCaller::ATTRIBUTE, new ApiCaller($workspaceId, $row->id, $row->prefix, $scopes, $row->sandbox()));
            $response = $next($request);
            $response->headers->set('X-RateLimit-Limit', (string) $perKey);
            $response->headers->set('X-RateLimit-Remaining', (string) $remaining);
            if ($row->sandbox()) {
                $response->headers->set('Trik-Sandbox', 'true');
            }

            return $response;
        });
    }

    private static function tooMany(int $seconds, string $code, ?int $limit = null): Problem
    {
        $detail = $code === 'monthly-quota-exceeded'
            ? 'This key has used its requests for the month. Raise its quota in Settings → Developers, or wait for the next month.'
            : 'Too many requests. Slow down and retry after Retry-After seconds.';

        return new Problem(429, $code, 'Too Many Requests', $detail, [], array_filter(['Retry-After' => (string) max(1, $seconds), 'X-RateLimit-Limit' => $limit === null ? null : (string) $limit, 'X-RateLimit-Remaining' => $limit === null ? null : '0']));
    }
}
