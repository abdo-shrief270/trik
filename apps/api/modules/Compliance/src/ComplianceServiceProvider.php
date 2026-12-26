<?php

declare(strict_types=1);

namespace Modules\Compliance;

use App\Support\Modules\ModuleServiceProvider;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Compliance\Infrastructure\Console\PruneCommand;
use Modules\Compliance\Infrastructure\Console\RetentionCommand;

/** Privacy requests (store platforms first, #333): data exports and redaction across modules, audited. */
final class ComplianceServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'compliance.requests.view' => 'See privacy requests received for the workspace',
            'compliance.requests.export' => "Download a customer's data export (personal data)",
            'compliance.requests.create' => "Record a customer's own request for their data or to be forgotten (#293)",
            'compliance.retention.view' => 'See how long conversations, media and logs are kept',
            'compliance.retention.manage' => 'Change how long conversations, media and logs are kept (#294)',
        ];
    }

    protected function bootModule(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PruneCommand::class, RetentionCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('compliance:prune')->dailyAt('03:40')->onOneServer()->withoutOverlapping(Overlap::minutes('compliance:prune'));
            $schedule->command('compliance:retention')->dailyAt('05:10')->onOneServer()->withoutOverlapping(Overlap::minutes('compliance:retention'));
        });
    }
}
