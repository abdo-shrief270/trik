<?php

declare(strict_types=1);

namespace Modules\Payments;

use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Payments\Application\Deposits;
use Modules\Payments\Application\DepositsPersonalData;
use Modules\Payments\Infrastructure\Console\TickCommand;

/** Deposits for risky COD orders (#191, #192) and the gateways they go through (the fake one until Paymob or Fawry). */
final class PaymentsServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'payments.deposits.record' => 'Ask customers for a deposit and mark deposits received with their proof',
            'payments.deposits.waive' => 'Waive a deposit so the order can be confirmed without it',
        ];
    }

    protected function bootModule(): void
    {
        // an order confirmed (without its deposit, e.g. by the store) or cancelled: its open deposit is no longer asked for
        Event::listen(OrderChanged::class, function (OrderChanged $event): void {
            if ($event->change === 'status_changed' && $event->to !== null && ! $event->to->isPendingConfirmation()) {
                app(Deposits::class)->cancelForOrder($event->orderId);
            }
        });
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'payments');
        app(PersonalDataRegistry::class)->register(DepositsPersonalData::class);

        if ($this->app->runningInConsole()) {
            $this->commands([TickCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('payments:tick')->everyMinute()->onOneServer()->withoutOverlapping();
        });
    }
}
