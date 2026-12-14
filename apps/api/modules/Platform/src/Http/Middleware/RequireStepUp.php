<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Middleware;

use App\Support\Cache\Durable;
use App\Support\Http\Problem;
use Closure;
use Illuminate\Http\Request;
use Modules\Platform\Application\StaffContext;
use Symfony\Component\HttpFoundation\Response;

/** Sensitive admin actions need an authenticator code from the last 10 minutes (ADR 0013 §3: POST /admin/step-up). */
final class RequireStepUp
{
    public function handle(Request $request, Closure $next): Response
    {
        $tokenId = app(StaffContext::class)->tokenId();

        if ($tokenId === null || ! Durable::store()->has(RequirePlatform::stepUpKey($tokenId))) {
            throw Problem::make(401, 'step-up-required', 'Enter a code from your authenticator app to continue.');
        }

        return $next($request);
    }
}
