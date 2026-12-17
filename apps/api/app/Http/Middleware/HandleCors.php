<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\HandleCors as Base;
use Illuminate\Http\Request;

/**
 * Laravel's CORS handling, minus `cors.open_paths`: public, cookie-less reads any site may fetch (the public API's
 * OpenAPI document, the order-tracking data, #288/#289). Those answer `Access-Control-Allow-Origin: *` themselves,
 * without credentials; the app's origin-and-credentials rules stay on every other /v1 route.
 */
final class HandleCors extends Base
{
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
