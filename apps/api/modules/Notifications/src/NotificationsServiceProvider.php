<?php

declare(strict_types=1);

namespace Modules\Notifications;

use App\Support\Events\IntegrationEvent;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Contacts\Application\Events\TaskReminded;
use Modules\Inbox\Application\Events\AssignedCustomersWrote;
use Modules\Inbox\Application\Events\ConversationAssigned;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\Inbox\Application\Events\MentionsCreated;
use Modules\Notifications\Application\Listeners;
use Modules\Notifications\Infrastructure\Console\PruneCommand;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\Orders\Application\Events\OrderDepositPaid;
use Modules\Orders\Application\Events\OrderNeedsCall;
use Modules\WhatsApp\Application\Events\TemplatesApproved;

/**
 * The per-person notifications feed (W64) and preferences (S1). Registered automatically; migrations and
 * src/Http/routes.php are loaded by the base class.
 */
final class NotificationsServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        //
    }

    protected function bootModule(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PruneCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('notifications:prune')->dailyAt('04:50')->onOneServer()->withoutOverlapping(Overlap::minutes('notifications:prune'));
        });

        Event::listen(MentionsCreated::class, [Listeners::class, 'mentionsCreated']);
        Event::listen(ConversationAssigned::class, [Listeners::class, 'conversationAssigned']);
        Event::listen(OrderDeliveryChanged::class, [Listeners::class, 'deliveryChanged']);
        Event::listen(OrderNeedsCall::class, [Listeners::class, 'orderNeedsCall']);
        Event::listen(OrderDepositPaid::class, [Listeners::class, 'depositPaid']);
        Event::listen(CustomersWrote::class, [Listeners::class, 'customersWrote']);
        Event::listen(AssignedCustomersWrote::class, [Listeners::class, 'assignedCustomersWrote']);
        Event::listen(TemplatesApproved::class, [Listeners::class, 'templatesApproved']);
        Event::listen(TaskReminded::class, [Listeners::class, 'taskReminded']);
        Event::listen(IntegrationEvent::class, [Listeners::class, 'integrationEvent']);
    }
}
