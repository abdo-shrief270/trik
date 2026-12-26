<?php

declare(strict_types=1);

namespace Modules\Team;

use App\Support\Contacts\ContactMergeSteps;
use App\Support\Inbox\TeamDirectory as TeamDirectoryContract;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Routing\BranchRouter;
use App\Support\Scheduling\Overlap;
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
            // supervision (WP27, the `supervision` feature)
            'team.supervision.view' => 'See the live view of agents and the queue, and agents\' activity (sign-in and active time)',
            'team.supervision.manage' => 'Take over and reassign conversations, and write coaching notes',
            'team.quality.view' => 'See quality checklists, reviews and scores',
            'team.quality.review' => 'Review agents\' conversations against a quality checklist',
            'team.quality.manage' => 'Manage quality checklists',
            'team.targets.view' => 'See targets, results and commission (only one\'s own without team.commission.view_all)',
            'team.commission.view_all' => 'See every agent\'s targets, results and commission (without it: only one\'s own)',
            'team.targets.manage' => 'Set agents\' monthly targets and commission',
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
            $schedule->command('team:tick')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('team:tick'));
            $schedule->command('team:tick --prune')->dailyAt('04:20')->onOneServer()->withoutOverlapping(Overlap::minutes('team:tick --prune'));
        });

        Event::listen(CustomersWrote::class, [Listeners::class, 'customersWrote']);
        Event::listen(ConversationAssigned::class, [Listeners::class, 'conversationAssigned']);
    }
}
