<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Http\Problem;
use App\Support\Maintenance\Maintenance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While Trik staff have maintenance mode on (#434), app writes answer 503 `maintenance` with the message in both
 * languages. Reads keep working. So do Trik HQ (`/v1/admin`), signing in and out (sellers can still look), the
 * real-time token, the marketing site's count of its visits, and webhooks (they only store raw deliveries; refusing
 * them would delay customers' messages). For a full freeze, the runbook stops the workers too.
 */
final class ReadOnlyDuringMaintenance
{
    private const array ALWAYS = [
        'v1/admin', 'v1/admin/*',
        'v1/auth/login', 'v1/auth/logout', 'v1/auth/two-factor/challenge',
        'v1/realtime/token',
        'v1/site/events', // the marketing site's count: one row's totals; refusing it would only log an error per visitor
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || ! $request->is('v1/*') || $request->is(...self::ALWAYS) || ! Maintenance::enabled()) {
            return $next($request);
        }
        $state = Maintenance::state();

        throw Problem::make(503, 'maintenance', $state['message_en'] ?? 'Trik is under maintenance: you can look, but changes are paused for a few minutes.', [
            'message' => ['ar' => $state['message_ar'], 'en' => $state['message_en']],
        ]);
    }
}
