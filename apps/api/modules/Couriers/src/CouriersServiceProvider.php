<?php

declare(strict_types=1);

namespace Modules\Couriers;

use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Couriers\Application\CustomerUpdates;
use Modules\Couriers\Application\Jobs\HandleReviewReply;
use Modules\Couriers\Domain\ReviewRating;
use Modules\Couriers\Infrastructure\Console\TickCommand;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\WhatsApp\Application\Events\MessageReceived;

/** Courier connectors (the contract and a fake one so far), delivery updates to customers, review requests. */
final class CouriersServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'couriers.settings.view' => 'See the delivery update and review request settings',
            'couriers.settings.manage' => 'Turn delivery updates and review requests on and set their templates',
            'couriers.shipments.create' => 'Book shipments with a courier',
        ];
    }

    protected function bootModule(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'couriers');

        Event::listen(OrderDeliveryChanged::class, fn (OrderDeliveryChanged $event) => app(CustomerUpdates::class)->deliveryChanged($event));
        // answers to a review request (#114), handled on the queue
        Event::listen(MessageReceived::class, function (MessageReceived $event): void {
            $parsed = ReviewRating::parse($event->message->replyId);
            if ($parsed !== null) {
                HandleReviewReply::dispatch($parsed[1], $parsed[0]->value, $event->message->from);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([TickCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('couriers:tick')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
        });
    }
}
