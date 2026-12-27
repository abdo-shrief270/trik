<?php

declare(strict_types=1);

/*
 * Only the Trik web app may call the API from a browser, with cookies (Sanctum SPA).
 * Mobile apps and servers don't use CORS.
 */
return [
    'paths' => ['v1/*', 'sanctum/csrf-cookie'],
    // public, cookie-less GETs any site may read: they send `Access-Control-Allow-Origin: *` themselves, without
    // credentials (App\Http\Middleware\HandleCors skips them): the public API's OpenAPI document and order tracking
    'open_paths' => ['v1/public/openapi.json', 'v1/track/*'],
    // called with a bearer token and never a cookie, from origins nobody can list: Shopify runs an app's extensions on its own
    // hosts, which "may change without notice". Any origin, without credentials (HandleCors): the token is what counts.
    'token_paths' => ['v1/store-pages/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', env('FRONTEND_URL', 'http://localhost:3000')))))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Content-Type', 'Authorization', 'X-Workspace-Id', 'X-Organization-Id', 'Idempotency-Key', 'X-Request-Id', 'X-XSRF-TOKEN', 'X-Requested-With', 'X-Unattended'],
    'exposed_headers' => ['X-Request-Id', 'Idempotent-Replayed', 'Retry-After'],
    'max_age' => 600,
    'supports_credentials' => true,
];
