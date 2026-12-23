<?php

declare(strict_types=1);

namespace Modules\MessageCosts;

use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;
use Modules\MessageCosts\Application\CostCounters;
use Modules\MessageCosts\Infrastructure\Console\SetRateCommand;
use Modules\WhatsApp\Application\Events\MessagesDelivered;

/** What WhatsApp messages cost: the live meter, the free tier, the budget and its alerts, estimates (#133–#136, #125). */
final class MessageCostsServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'message_costs.budget.manage' => 'Set the monthly message budget, its caps and the hard stop',
        ];
    }

    protected function bootModule(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'message_costs');
        if ($this->app->runningInConsole()) {
            $this->commands([SetRateCommand::class]);
        }

        // Synchronous, inside the webhook batch's transaction (see MessagesDelivered): one statement per batch.
        Event::listen(MessagesDelivered::class, CostCounters::class);
    }
}
