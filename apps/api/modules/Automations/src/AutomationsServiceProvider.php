<?php

declare(strict_types=1);

namespace Modules\Automations;

use App\Support\Automations\KeywordAnswers;
use App\Support\Contacts\ContactMergeSteps;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Automations\Application\AutomationsMergeStep;
use Modules\Automations\Application\AutomationsPersonalData;
use Modules\Automations\Application\InboundMatches;
use Modules\Automations\Application\Listeners;
use Modules\Automations\Infrastructure\Console\TickCommand;
use Modules\Inbox\Application\Events\ConversationTagged;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderDeliveryChanged;

/**
 * Automations (WP21: #245, #131, #130, #240): rules, flows and journeys; keyword and FAQ answers; the recipe library.
 * Behind the `automations` feature.
 */
final class AutomationsServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'automations.automations.view' => 'See automations, their versions, runs and results',
            'automations.automations.manage' => 'Create, edit, test, publish, pause and archive automations (their messages go out automatically)',
        ];
    }

    protected function registerModule(): void
    {
        $this->app->bind(KeywordAnswers::class, InboundMatches::class);
    }

    protected function bootModule(): void
    {
        // its part of a customer merge (#273)
        app(ContactMergeSteps::class)->register('automations', AutomationsMergeStep::class);
        app(PersonalDataRegistry::class)->register(AutomationsPersonalData::class); // privacy requests (#293)

        if ($this->app->runningInConsole()) {
            $this->commands([TickCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('automations:tick')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('automations:tick'));
            $schedule->command('automations:tick --prune')->dailyAt('04:35')->onOneServer()->withoutOverlapping(Overlap::minutes('automations:tick --prune'));
        });

        Event::listen(CustomersWrote::class, [Listeners::class, 'customersWrote']);
        Event::listen(OrderChanged::class, [Listeners::class, 'orderChanged']);
        Event::listen(OrderDeliveryChanged::class, [Listeners::class, 'deliveryChanged']);
        Event::listen(ConversationTagged::class, [Listeners::class, 'conversationTagged']);
    }
}
