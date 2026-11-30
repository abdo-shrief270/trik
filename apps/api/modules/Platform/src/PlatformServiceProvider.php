<?php

declare(strict_types=1);

namespace Modules\Platform;

use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Modules\Platform\Application\ScheduleRecorder;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Http\Middleware\AuditAdminRequest;
use Modules\Platform\Http\Middleware\RequirePlatform;
use Modules\Platform\Http\Middleware\RequireStepUp;
use Modules\Platform\Infrastructure\Console\MaintainCommand;
use Modules\Platform\Infrastructure\Console\RunDeletionsCommand;
use Modules\Platform\Infrastructure\Console\StaffCommand;
use Modules\Platform\Infrastructure\PlatformGate;

/**
 * Platform administration (ADR 0013): staff, the admin API's guard, the platform audit log. Runtime callbacks
 * resolve services with app() (Octane: never this provider's container).
 */
final class PlatformServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        $this->app->scoped(StaffContext::class);
        $this->app->bind(Application\Lab\LabTransport::class, Infrastructure\Lab\HttpLabTransport::class);
    }

    protected function bootModule(): void
    {
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('platform', RequirePlatform::class);
        $router->aliasMiddleware('platform.step-up', RequireStepUp::class);
        $router->aliasMiddleware('platform.audit', AuditAdminRequest::class);

        Gate::before(fn (?Authenticatable $user, string $ability) => app(PlatformGate::class)->before($ability));
        RateLimiter::for('status', fn (Request $request) => Limit::perMinute(60)->by('status:'.$request->ip()));
        RateLimiter::for('platform-sign-in', fn (Request $request) => Limit::perMinute(10)->by('platform-sign-in:'.$request->ip()));

        // An admin token works only on /v1/admin; anywhere else it doesn't authenticate at all.
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
                && ($token->getAttribute('abilities') !== [RequirePlatform::ABILITY] || request()->is('v1/admin', 'v1/admin/*'))
        );

        if ($this->app->runningInConsole()) {
            $this->commands([StaffCommand::class, MaintainCommand::class, RunDeletionsCommand::class]);
        }
        // the scheduler's last run per task, for Trik HQ's health page (#425)
        Event::listen(ScheduledTaskStarting::class, [ScheduleRecorder::class, 'starting']);
        Event::listen(ScheduledTaskFinished::class, [ScheduleRecorder::class, 'finished']);
        Event::listen(ScheduledTaskFailed::class, [ScheduleRecorder::class, 'failed']);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('platform:maintain')->dailyAt('02:20')->onOneServer()->withoutOverlapping();
            $schedule->command('platform:run-deletions')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
        });
    }
}
