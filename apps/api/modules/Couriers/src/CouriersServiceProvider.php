<?php

declare(strict_types=1);

namespace Modules\Couriers;

use App\Support\Contacts\ContactMergeSteps;
use App\Support\Features\Features;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Profit\CourierFees;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Contacts\Domain\StopWords;
use Modules\Couriers\Application\CouriersMergeStep;
use Modules\Couriers\Application\CouriersPersonalData;
use Modules\Couriers\Application\CustomerUpdates;
use Modules\Couriers\Application\Jobs\HandleRescueReply;
use Modules\Couriers\Application\Jobs\HandleReviewReply;
use Modules\Couriers\Application\Rescues;
use Modules\Couriers\Application\SettledCourierFees;
use Modules\Couriers\Application\Shipments;
use Modules\Couriers\Domain\RescueAnswer;
use Modules\Couriers\Domain\ReviewRating;
use Modules\Couriers\Infrastructure\Console\TickCommand;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\WhatsApp\Application\Events\MessageReceived;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Domain\Direction;

/**
 * Courier connectors (the contract, the fake courier and Bosta), seller accounts, handoff and labels, tracking (webhooks
 * and polling), settlements, delivery updates and review requests, delivery rescue, scorecards and suggestions, returns
 * and exchanges.
 */
final class CouriersServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        // the courier's settled fee per order, for the true profit (#220)
        $this->app->bind(CourierFees::class, SettledCourierFees::class);
    }

    protected function permissions(): array
    {
        return [
            'couriers.settings.view' => 'See the delivery update and review request settings',
            'couriers.settings.manage' => 'Turn delivery updates, review requests and delivery rescue on and set their templates',
            'couriers.shipments.create' => 'Book shipments with a courier, in bulk too, print labels, reschedule and send address changes',
            'couriers.accounts.view' => 'See the connected courier accounts',
            'couriers.accounts.manage' => 'Connect, change and disconnect courier accounts',
            'couriers.settlements.view' => 'See courier settlement reports',
            'couriers.settlements.manage' => 'Import courier settlement reports',
            'couriers.scorecard.view' => 'See the courier scorecard by zone',
            'couriers.returns.request' => 'Record a customer\'s return or exchange request',
            'couriers.returns.manage' => 'Approve, reject and settle returns and exchanges, and book their pickup',
        ];
    }

    protected function bootModule(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'couriers');
        app(PersonalDataRegistry::class)->register(CouriersPersonalData::class);
        app(ContactMergeSteps::class)->register('couriers', CouriersMergeStep::class); // a customer merge (#273)

        // booked already, then paid or changed: the courier still has the old amount
        Event::listen(OrderChanged::class, function (OrderChanged $event): void {
            if ($event->part !== null && $event->origin === null) {
                app(Shipments::class)->amountChanged($event->orderId);
            }
        });
        Event::listen(OrderDeliveryChanged::class, fn (OrderDeliveryChanged $event) => app(CustomerUpdates::class)->deliveryChanged($event));
        // answers to a review request (#114) and to a delivery rescue (#196), handled on the queue
        Event::listen(MessageReceived::class, function (MessageReceived $event): void {
            $review = ReviewRating::parse($event->message->replyId);
            if ($review !== null) {
                HandleReviewReply::dispatch($review[1], $review[0]->value, $event->message->from, $event->messageId);

                return;
            }
            $rescue = RescueAnswer::parse($event->message->replyId);
            if ($rescue !== null) {
                HandleRescueReply::dispatch($rescue[1], $rescue[0], $event->message->from, $event->messageId, $event->writtenAt());
            }
        });
        // the corrected address after a failed attempt (#196): in the batch's transaction (documented in MessagesLogged),
        // set-based, and with no query at all unless the workspace has a rescue waiting for an address
        Event::listen(MessagesLogged::class, function (MessagesLogged $event): void {
            $inbound = [];
            foreach ($event->messages as $m) {
                if ($m->direction === Direction::Inbound && ($m->type === 'location' || ($m->type === 'text' && ! StopWords::matches($m->preview)))) {
                    $inbound[] = ['message_id' => $m->messageId, 'phone' => $m->contactPhone];
                }
            }
            if ($inbound !== [] && Features::enabled('couriers', $event->workspaceId)) {
                app(Rescues::class)->routeAddressReplies($event->workspaceId, $inbound);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([TickCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('couriers:tick')->everyFiveMinutes()->onOneServer()->withoutOverlapping(Overlap::minutes('couriers:tick'));
        });
    }
}
