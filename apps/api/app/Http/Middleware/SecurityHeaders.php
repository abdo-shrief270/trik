<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Safe defaults for an API. HSTS is added when the request came over HTTPS (and at the edge). */
final class SecurityHeaders
{
    /** Request attribute: this response's frame-ancestors names who may frame it (Commerce\Http\ShopifyPage). */
    public const string FRAMED = 'trik.framed';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        // only Trik's page inside the Shopify admin may be framed; its own Content-Security-Policy names by whom
        if ($request->attributes->get(self::FRAMED) !== true) {
            $headers->set('X-Frame-Options', 'DENY');
        }
        $headers->set('Referrer-Policy', 'no-referrer');
        // a response meant for other sites (the website chat button's script, #139) says so itself
        if (! $headers->has('Cross-Origin-Resource-Policy')) {
            $headers->set('Cross-Origin-Resource-Policy', 'same-site');
        }

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
