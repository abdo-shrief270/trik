<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\HandleCors as Base;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Laravel's CORS handling, with two kinds of path it doesn't touch:
 *  - `cors.open_paths`: public, cookie-less reads any site may fetch (the public API's OpenAPI document, the order-tracking
 *    data, #288/#289). Those answer `Access-Control-Allow-Origin: *` themselves, without credentials;
 *  - `cors.token_paths`: called with a bearer token from pages whose origin can't be listed (Shopify's extensions). Any
 *    origin, without credentials, preflights answered here: a browser sends no cookie with `*`, so there is no session
 *    for another site to borrow.
 * The app's origin-and-credentials rules stay on every other /v1 route.
 */
final class HandleCors extends Base
{
    private const array ANY_ORIGIN = ['Access-Control-Allow-Origin' => '*'];

    /** @param Request $request */
    public function handle($request, Closure $next)
    {
        if (! $request->is(...(array) config('cors.token_paths', []))) {
            return parent::handle($request, $next);
        }
        if ($request->isMethod('OPTIONS')) { // carries no token: says what may be asked, and nothing runs
            return new Response('', 204, [
                ...self::ANY_ORIGIN,
                'Access-Control-Allow-Methods' => 'GET, POST, PUT',
                'Access-Control-Allow-Headers' => 'Accept, Accept-Language, Authorization, Content-Type, Idempotency-Key, X-Request-Id',
                'Access-Control-Max-Age' => '600',
            ]);
        }
        $response = $next($request);
        $response->headers->add([...self::ANY_ORIGIN, 'Access-Control-Expose-Headers' => 'Retry-After, X-Request-Id, X-Shopify-Retry-Invalid-Session-Request']);

        return $response;
    }

    protected function hasMatchingPath(Request $request): bool
    {
        foreach ((array) config('cors.open_paths', []) as $path) {
            if ($request->is((string) $path)) {
                return false;
            }
        }

        return parent::hasMatchingPath($request);
    }
}
