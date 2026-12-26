<?php

declare(strict_types=1);

namespace Modules\Platform;

use App\Support\Limits\AccountLimits;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Scheduling\Overlap;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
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
use Modules\Identity\Application\Events\EmailChanged;
use Modules\Identity\Application\Events\PasswordChanged;
use Modules\Platform\Application\PlatformAccountLimits;
use Modules\Platform\Application\ScheduleRecorder;
use Modules\Platform\Application\SecurityChanges;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Http\Middleware\AuditAdminRequest;
use Modules\Platform\Http\Middleware\RequirePlatform;
use Modules\Platform\Http\Middleware\RequireStepUp;
use Modules\Platform\Infrastructure\Console\DemoCommand;
use Modules\Platform\Infrastructure\Console\FeaturesRollbackGuardCommand;
use Modules\Platform\Infrastructure\Console\FeaturesTickCommand;
use Modules\Platform\Infrastructure\Console\MaintainCommand;
use Modules\Platform\Infrastructure\Console\RunDeletionsCommand;
use Modules\Platform\Infrastructure\Console\StaffCommand;
use Modules\Platform\Infrastructure\Console\WatchCommand;
use Modules\Platform\Infrastructure\PlatformGate;

/**
 * Platform administration (ADR 0013): staff, the admin API's guard, the platform audit log. Runtime callbacks
 * resolve services with app() (Octane: never this provider's container).
 */
final class PlatformServiceProvider extends ModuleServiceProvider
{
    /** The container's stdout (docker logs), writable from a background task's shell */
    private const string CONTAINER_LOG = '/proc/1/fd/1';

    protected function registerModule(): void
    {
        $this->app->scoped(StaffContext::class);
        $this->app->bind(Application\Lab\LabTransport::class, Infrastructure\Lab\HttpLabTransport::class);
        $this->app->bind(Application\TableStats::class, Infrastructure\Database\PostgresTableStats::class);
        $this->app->bind(AccountLimits::class, PlatformAccountLimits::class); // per-account limits (#424); not a singleton (Octane)
    }

    protected function bootModule(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'platform');
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('platform', RequirePlatform::class);
        $router->aliasMiddleware('platform.step-up', RequireStepUp::class);
        $router->aliasMiddleware('platform.audit', AuditAdminRequest::class);

        Gate::before(fn (?Authenticatable $user, string $ability) => app(PlatformGate::class)->before($ability));
        RateLimiter::for('status', fn (Request $request) => Limit::perMinute(60)->by('status:'.$request->ip()));
        // per address, then for everyone together (what one busy evening may write)
        RateLimiter::for('site-events', fn (Request $request) => [Limit::perMinute(120)->by('site-events:'.$request->ip()), Limit::perMinute(3000)->by('site-events')]);
        RateLimiter::for('platform-sign-in', fn (Request $request) => Limit::perMinute(10)->by('platform-sign-in:'.$request->ip()));

        // An admin token works only on /v1/admin; anywhere else it doesn't authenticate at all.
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
                && ($token->getAttribute('abilities') !== [RequirePlatform::ABILITY] || request()->is('v1/admin', 'v1/admin/*'))
        );

        if ($this->app->runningInConsole()) {
            $this->commands([StaffCommand::class, DemoCommand::class, MaintainCommand::class, RunDeletionsCommand::class, WatchCommand::class, FeaturesTickCommand::class, FeaturesRollbackGuardCommand::class]);
        }
        // a seller's password reset goes to the platform audit log (#515), inside the reset's transaction
        Event::listen(PasswordReset::class, [SecurityChanges::class, 'passwordReset']);
        Event::listen(PasswordChanged::class, [SecurityChanges::class, 'passwordChanged']);
        Event::listen(EmailChanged::class, [SecurityChanges::class, 'emailChanged']);
        // the scheduler's last run per task, for Trik HQ's health page (#425)
        Event::listen(ScheduledTaskStarting::class, [ScheduleRecorder::class, 'starting']);
        Event::listen(ScheduledTaskFinished::class, [ScheduleRecorder::class, 'finished']);
        Event::listen(ScheduledTaskFailed::class, [ScheduleRecorder::class, 'failed']);
        Event::listen(ScheduledBackgroundTaskFinished::class, [ScheduleRecorder::class, 'backgroundFinished']);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('platform:maintain')->dailyAt('02:20')->onOneServer()->withoutOverlapping(Overlap::minutes('platform:maintain'));
            $schedule->command('platform:run-deletions')->everyFiveMinutes()->onOneServer()->withoutOverlapping(Overlap::minutes('platform:run-deletions'));
            // feature flags v2: releases happen when read; this records them, ends overrides and sends the notices
            $schedule->command('platform:features-tick')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('platform:features-tick'));
            // operational alerts: in the background (its HTTP and SMTP calls never hold up the other tasks), its output
            // to the container's log (PID 1 is `schedule:work`, the same user; elsewhere, nowhere)
            $schedule->command('platform:watch')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('platform:watch'))->runInBackground()
                ->appendOutputTo(is_writable(self::CONTAINER_LOG) ? self::CONTAINER_LOG : '/dev/null');
        });
    }
}
