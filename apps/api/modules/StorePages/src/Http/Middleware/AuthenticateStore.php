<?php

declare(strict_types=1);

namespace Modules\StorePages\Http\Middleware;

use App\Support\Commerce\StoreCaller;
use App\Support\Commerce\StoreCallerResolver;
use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Closure;
use Illuminate\Http\Request;
use Modules\Commerce\Application\StorePages\ConnectedStores;
use Modules\StorePages\Application\StoreLimits;
use Symfony\Component\HttpFoundation\Response;

/**
 * The store pages API's authentication: the caller is a connected store. One of the tagged StoreCallerResolvers verifies the
 * credential (a store API key, or Shopify's session token), then the request runs inside that store's workspace. Refused:
 * a credential nobody recognises or that doesn't verify (401; repeated failures from one address are 429), a workspace where
 * `store_pages`, `commerce`, `orders` or the store's connector is off (404, before anything about the store is said), a suspended
 * workspace (423), a credential without the route's scope (403), and more than the requests a minute per store and per
 * address (429). The one exception is LEAVE: a leaked or unwanted key can always be ended by whoever has it, so neither the
 * flags, a suspension nor its scopes stand in the way. Nothing is kept by a browser or a proxy (`Cache-Control: no-store`).
 *
 * Usage: `->middleware(AuthenticateStore::class.':'.StoreCaller::READ)`.
 */
final class AuthenticateStore
{
    public const string CALLER = 'trik.store_pages.caller';

    /** @param iterable<StoreCallerResolver> $resolvers */
    public function __construct(private readonly iterable $resolvers, private readonly TenantContext $tenant, private readonly ConnectedStores $stores) {}

    public static function caller(Request $request): StoreCaller
    {
        $caller = $request->attributes->get(self::CALLER);

        return $caller instanceof StoreCaller ? $caller : throw self::refused();
    }

    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $failures = (int) config('store_pages.failures_per_minute', 30);
        StoreLimits::check('failures:'.$request->ip(), $failures);
        // a shop's own server asks for all its shoppers' links: a busy hour there never shuts its team's page
        $scope === StoreCaller::SHOPPER
            ? StoreLimits::hit('shopper-address:'.$request->ip(), (int) config('store_pages.shopper_links_per_minute', 600), 60)
            : StoreLimits::hit('address:'.$request->ip(), (int) config('store_pages.address_requests_per_minute', 300), 60);

        $caller = $this->verify($request);
        if ($caller === null) {
            StoreLimits::hit('failures:'.$request->ip(), $failures, 60);

            throw self::refused();
        }
        $ws = $caller->workspaceId;
        $leaving = $scope === StoreCaller::LEAVE;
        foreach ($leaving ? [] : ['commerce', 'orders', 'store_pages'] as $needed) { // orders: as the app's board and confirmation settings
            if (! Features::enabled($needed, $ws)) {
                throw Problem::notFound();
            }
        }
        if (! $leaving && WorkspaceStatus::suspended($ws)) {
            throw Problem::make(423, 'workspace-suspended', 'This workspace is suspended.');
        }

        return $this->tenant->run($ws, function () use ($request, $next, $scope, $caller, $ws, $leaving): Response {
            $feature = $this->stores->feature($caller->storeId); // the store must be connected now, whatever the resolver said
            if ($feature === false) {
                throw self::refused();
            }
            if (! $leaving && $feature !== null && ! Features::enabled($feature, $ws)) {
                throw Problem::notFound();
            }
            if (! $leaving && ! $caller->can($scope)) {
                throw Problem::forbidden('insufficient-scope', "This credential doesn't have the {$scope} scope.");
            }
            $scope === StoreCaller::SHOPPER
                ? StoreLimits::hit('shoppers:'.$caller->storeId, (int) config('store_pages.shopper_links_per_minute', 600), 60)
                : StoreLimits::hit('store:'.$caller->storeId, (int) config('store_pages.store_requests_per_minute', 240), 60);
            $request->attributes->set(self::CALLER, $caller);

            $response = $next($request);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        });
    }

    private function verify(Request $request): ?StoreCaller
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver->recognises($request)) {
                return $resolver->resolve($request);
            }
        }

        return null;
    }

    private static function refused(): Problem
    {
        return Problem::make(401, 'invalid-store-credential', 'Connect the store to Trik again: its key or session is missing, unknown, revoked or expired.');
    }
}
