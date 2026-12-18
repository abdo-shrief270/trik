<?php

declare(strict_types=1);

namespace Modules\Team;

use App\Support\Contacts\ContactMergeSteps;
use App\Support\Inbox\TeamDirectory as TeamDirectoryContract;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Routing\BranchRouter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Inbox\Application\Events\ConversationAssigned;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\Team\Application\Branches;
use Modules\Team\Application\Listeners;
use Modules\Team\Application\TeamDirectory;
use Modules\Team\Application\TeamMergeStep;
use Modules\Team\Infrastructure\Console\TickCommand;

/**
 * Team management: teams (#84), agent status and capacity (#86), working hours (#59), smart assignment (#58), welcome
 * and away messages (#132), response-time targets (#231), branches (#291).
 */
final class TeamServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'workspace.teams.view' => 'See teams, working hours and the inbox rules (assignment, messages, response targets)',
            'workspace.teams.manage' => 'Manage teams, working hours, assignment, welcome and away messages, response targets, and agents\' capacity, shifts and status',
            'workspace.branches.view' => 'See the branches and the places each one serves',
            'workspace.branches.manage' => 'Create, change and delete branches (the places they serve and their team)',
        ];
    }

    protected function registerModule(): void
    {
        $this->app->bind(TeamDirectoryContract::class, TeamDirectory::class);
        $this->app->bind(BranchRouter::class, Branches::class);
    }

    protected function bootModule(): void
    {
        // its part of a customer merge (#273)
        app(ContactMergeSteps::class)->register('team', TeamMergeStep::class);
        if ($this->app->runningInConsole()) {
            $this->commands([TickCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('team:tick')->everyMinute()->onOneServer()->withoutOverlapping();
            $schedule->command('team:tick --prune')->dailyAt('04:20')->onOneServer()->withoutOverlapping();
        });

        Event::listen(CustomersWrote::class, [Listeners::class, 'customersWrote']);
        Event::listen(ConversationAssigned::class, [Listeners::class, 'conversationAssigned']);
    }
}
