<?php

declare(strict_types=1);

namespace Modules\Support;

use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The help desk (plan 2 in docs/plan/hq): sellers' requests to Trik support and Trik HQ's desk. Staff permissions
 * (`platform.desk.*`) are in the platform catalogue (Modules\Platform\Domain\PlatformRole).
 */
final class SupportServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        //
    }

    protected function bootModule(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'support');

        // a seller's messages to support: 10 an hour per user (a named limiter: its own counter)
        RateLimiter::for('support-requests', fn (Request $request) => Limit::perHour(10)->by('support:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}
