<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Middleware;

use App\Support\Cache\Durable;
use App\Support\Http\Problem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Identity\Application\StaffCredentials;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Application\StaffDirectory;
use Modules\Platform\Infrastructure\CloudflareAccess;
use Symfony\Component\HttpFoundation\Response;

/**
 * The gate in front of /v1/admin (ADR 0013 §3), after auth:sanctum. Anything short of "staff, with two-step sign-in,
 * through Cloudflare Access, with an admin session token" answers 404: the admin API doesn't advertise itself.
 * An admin session ends after 30 idle minutes (and at most 8 hours, the token's own expiry).
 */
final class RequirePlatform
{
    public const string ABILITY = 'platform';

    public const string UNATTENDED = 'X-Unattended';

    public function handle(Request $request, Closure $next): Response
    {
        $access = app(CloudflareAccess::class)->verify($request);
        // resolved here, not by auth:sanctum: signed out answers 404 like everything else, not a telling 401
        $user = auth('sanctum')->user();
        $token = $user?->currentAccessToken();

        if ($access === null || $user === null || ! $token instanceof PersonalAccessToken || $token->getAttribute('abilities') !== [self::ABILITY]) {
            throw Problem::notFound();
        }
        auth()->shouldUse('sanctum');

        $userId = (string) $user->getAuthIdentifier();
        $role = app(StaffDirectory::class)->roleOf($userId);
        $identity = app(StaffCredentials::class);
        $profile = $identity->profile($userId);

        if ($role === null || $profile === null || ! $identity->twoFactorEnabled($userId)
            || ($access['email'] !== null && $access['email'] !== mb_strtolower($profile['email']))) {
            $token->delete();
            throw Problem::notFound();
        }

        $idleKey = self::idleKey((int) $token->getKey());
        if (! Durable::store()->has($idleKey)) {
            $token->delete();
            throw Problem::make(401, 'admin-session-expired', 'Your admin session ended. Sign in again.');
        }
        // a screen that reads by itself is not somebody at the desk: HQ says when nobody has touched the page for a while
        if (! $request->hasHeader(self::UNATTENDED)) {
            Durable::store()->put($idleKey, true, now()->addMinutes((int) config('trik.platform.session.idle_minutes', 30)));
        }

        // staff's own limit, counted per admin session (only now: strangers got their 404 above)
        if (! RateLimiter::attempt("platform:requests:{$token->getKey()}", 120, fn () => true, 60)) {
            throw Problem::make(429, 'rate-limited', 'Too many requests. Wait a minute.');
        }

        app(StaffContext::class)->set($userId, $role, $profile['email'], (int) $token->getKey());

        return $next($request);
    }

    public static function idleKey(int $tokenId): string
    {
        return "platform:idle:{$tokenId}";
    }

    public static function stepUpKey(int $tokenId): string
    {
        return "platform:step-up:{$tokenId}";
    }
}
