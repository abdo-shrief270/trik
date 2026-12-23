<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureEmailIsVerified;
use Illuminate\Routing\Route as RouteInstance;
use Illuminate\Support\Facades\Route;

/**
 * The web app does not ask for what an unconfirmed email is refused (apps/web/app/utils/confirmedEmail.ts, by the first
 * part of the path). A part listed there may hold no route such a person may use, and a new gated part belongs there.
 */
it('keeps the web app\'s list of what needs a confirmed email in step with the routes', function (): void {
    preg_match('/CONFIRMED_ONLY = new Set\(\[(.*?)\]\)/s', (string) file_get_contents(base_path('../web/app/utils/confirmedEmail.ts')), $m);
    preg_match_all("/'([a-z-]+)'/", $m[1] ?? '', $listed);
    $gated = $open = [];
    /** @var RouteInstance $route */
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $uri = $route->uri();
        $middleware = $route->gatherMiddleware();
        if (! in_array('GET', $route->methods(), true) || ! str_starts_with($uri, 'v1/') || str_starts_with($uri, 'v1/admin') || $uri === 'v1/billing/plans' || ! in_array('auth:sanctum', $middleware, true)) {
            continue;
        }
        $part = explode('/', $uri)[1];
        in_array('verified.email', $middleware, true) || in_array(EnsureEmailIsVerified::class, $middleware, true) ? $gated[$part] = $uri : $open[$part] = $uri;
    }
    $listed = $listed[1];
    sort($listed);
    ksort($gated);
    expect($listed)->toBe(array_keys($gated))->and(array_intersect_key($open, $gated))->toBe([]);
});
