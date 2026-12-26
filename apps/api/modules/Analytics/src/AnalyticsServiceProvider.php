<?php

declare(strict_types=1);

namespace Modules\Analytics;

use App\Support\Modules\ModuleServiceProvider;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Analytics\Infrastructure\Console\PilotReportCommand;
use Modules\Analytics\Infrastructure\Console\ReportsTickCommand;

/** Reports: pilot results (#345), the confirmation report (#142), the dashboard, funnel, agents, campaigns and costs (#140–#145), exports, schedules and the digest (#226, #227). */
final class AnalyticsServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'analytics.reports.view' => 'See results and download reports',
            'analytics.reports.manage' => 'Set the go-live date of the results and schedule emailed reports',
            'analytics.performance.view' => 'See agent performance (only your own row without the reports permission)',
        ];
    }

    protected function bootModule(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'analytics');
        if ($this->app->runningInConsole()) {
            $this->commands([PilotReportCommand::class, ReportsTickCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('analytics:tick')->everyFifteenMinutes()->onOneServer()->withoutOverlapping(Overlap::minutes('analytics:tick'));
        });
    }
}
