<?php

declare(strict_types=1);

namespace Modules\Campaigns;

use App\Support\Modules\ModuleServiceProvider;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Campaigns\Infrastructure\Console\TickCommand;

/** Campaigns v1 (#123): template broadcasts to the consent-allowed audience, now or scheduled, outside quiet hours. */
final class CampaignsServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'campaigns.campaigns.view' => 'See campaigns, their audience size and their results',
            'campaigns.campaigns.create' => 'Create and edit draft campaigns',
            'campaigns.campaigns.send' => 'Send or schedule a campaign',
            'campaigns.campaigns.cancel' => 'Cancel a campaign, also while it is sending',
        ];
    }

    protected function bootModule(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([TickCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('campaigns:tick')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('campaigns:tick'));
        });
    }
}
