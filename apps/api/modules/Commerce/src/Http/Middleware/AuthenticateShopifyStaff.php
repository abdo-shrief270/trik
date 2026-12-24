<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Middleware;

use App\Support\Http\Problem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Commerce\Application\Shopify\ShopifyVisitor;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requests of Trik's page inside the Shopify admin before (or while) its shop is linked: `Authorization: Bearer <ID token>`,
 * verified in full on every request, from a staff member (a checkout's token is refused). Never a Trik session: cookies
 * are not read. Repeated failures from one address are 429.
 */
final class AuthenticateShopifyStaff
{
    private const string VISITOR = 'trik.shopify.visitor';

    private const int FAILURES_PER_MINUTE = 30;

    public static function visitor(Request $request): ShopifyVisitor
    {
        $visitor = $request->attributes->get(self::VISITOR);

        return $visitor instanceof ShopifyVisitor ? $visitor : throw self::refused();
    }

    public function handle(Request $request, Closure $next): Response
    {
        $failures = 'shopify-page-failures:'.$request->ip();
        if (RateLimiter::tooManyAttempts($failures, self::FAILURES_PER_MINUTE)) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many requests. Slow down and retry after Retry-After seconds.', [],
                ['Retry-After' => (string) max(1, RateLimiter::availableIn($failures))]);
        }
        $visitor = ShopifyVisitor::from($request);
        if ($visitor === null || $visitor->userId === null) {
            RateLimiter::hit($failures, 60);

            throw self::refused();
        }
        $request->attributes->set(self::VISITOR, $visitor);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** App Bridge answers this header by asking Shopify for a new token and sending the request once more. */
    public static function refused(): Problem
    {
        return new Problem(401, 'invalid-session-token', 'Unauthorized', 'Shopify\'s session token is missing, invalid or expired.', [],
            ['X-Shopify-Retry-Invalid-Session-Request' => '1', 'Cache-Control' => 'no-store']);
    }
}
