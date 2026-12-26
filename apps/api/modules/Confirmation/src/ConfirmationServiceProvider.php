<?php

declare(strict_types=1);

namespace Modules\Confirmation;

use App\Support\Messaging\FakeSmsSender;
use App\Support\Messaging\SmsSender;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Orders\ConfirmationLadders;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Confirmation\Application\AddressRequestsPersonalData;
use Modules\Confirmation\Application\BoardLadders;
use Modules\Confirmation\Application\Listeners;
use Modules\Confirmation\Application\Upsell;
use Modules\Confirmation\Infrastructure\Console\TickCommand;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderChangeDecided;
use Modules\Orders\Application\Events\OrderItemsSynced;
use Modules\Payments\Application\Events\DepositConfirmedOrder;
use Modules\Payments\Application\Events\DepositExpired;
use Modules\WhatsApp\Application\Events\MessageReceived;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;
use Modules\WhatsApp\Domain\MessageStatus;

/** The confirmation engine: template on new COD orders, button replies, reminders, escalation. */
final class ConfirmationServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'confirmation.settings.view' => 'See the order confirmation settings',
            'confirmation.settings.manage' => 'Turn order confirmation on and set its template, delays, replies, risk actions, deposits, checks, upsell and call queue',
            'confirmation.calls.work' => 'Work the call queue: take calls, dial customers and record how each call went',
            'confirmation.holds.release' => 'Release an order held by a risk action or a duplicate check',
        ];
    }

    protected function registerModule(): void
    {
        // no SMS provider yet (#198): the fake one sends nothing; a real one is bound here instead
        $this->app->bindIf(SmsSender::class, FakeSmsSender::class);
        $this->app->bind(ConfirmationLadders::class, BoardLadders::class); // the board's rows (W3)
    }

    protected function bootModule(): void
    {
        Event::listen(OrderChanged::class, [Listeners::class, 'orderChanged']);
        Event::listen(MessageReceived::class, Listeners::messageReceived(...));
        Event::listen(MessagesLogged::class, [Listeners::class, 'messagesLogged']);
        Event::listen(OrderChangeDecided::class, [Listeners::class, 'orderChangeDecided']);
        // (looked at here: the listeners are not built for each of the thousands that are no failure)
        Event::listen(MessageStatusChanged::class, function (MessageStatusChanged $event): void {
            if ($event->status === MessageStatus::Failed) {
                app(Listeners::class)->messageStatusChanged($event);
            }
        });
        // an accepted add-on reached the store with the order's items (#188)
        Event::listen(OrderItemsSynced::class, fn (OrderItemsSynced $event) => app(Upsell::class)->storeHasItems($event->orderId));
        Event::listen(DepositExpired::class, [Listeners::class, 'depositExpired']);
        Event::listen(DepositConfirmedOrder::class, [Listeners::class, 'depositConfirmedOrder']);
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'confirmation');
        app(PersonalDataRegistry::class)->register(AddressRequestsPersonalData::class);

        if ($this->app->runningInConsole()) {
            $this->commands([TickCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('confirmation:tick')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('confirmation:tick'));
        });
    }
}
