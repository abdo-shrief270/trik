<?php

declare(strict_types=1);

namespace Modules\Payments;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Scheduling\Overlap;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Domain\OrderStatus;
use Modules\Payments\Application\Deposits;
use Modules\Payments\Application\DepositsPersonalData;
use Modules\Payments\Application\Jobs\OfferPrepaid;
use Modules\Payments\Application\PaymentLinks;
use Modules\Payments\Infrastructure\Console\TickCommand;
use Modules\Payments\Infrastructure\Models\PaymentsSettings;

/** Deposits for risky COD orders (#191, #192) and the gateways they go through (the fake one until Paymob or Fawry). */
final class PaymentsServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'payments.deposits.record' => 'Ask customers for a deposit and mark deposits received with their proof',
            'payments.deposits.waive' => 'Waive a deposit so the order can be confirmed without it',
            'payments.accounts.view' => 'See the payment gateway accounts and payment link settings',
            'payments.accounts.manage' => 'Connect payment gateway accounts and change the payment link settings',
            'payments.links.create' => 'Make, send and cancel payment links and prepaid offers for orders',
            'payments.links.refund' => 'Refund payments through the gateway',
        ];
    }

    protected function bootModule(): void
    {
        // an order confirmed (without its deposit, e.g. by the store) or cancelled: its open deposit is no longer asked for
        Event::listen(OrderChanged::class, function (OrderChanged $event): void {
            if ($event->change === 'status_changed' && $event->to !== null && ! $event->to->isPendingConfirmation()) {
                app(Deposits::class)->cancelForOrder($event->orderId);
            }
            // payment links (#215, #189): a cancelled order's open links close; a confirmed one may get the prepaid offer
            if ($event->change === 'status_changed' && EnsureFeatureEnabled::enabled('payment_links', $event->workspaceId)) {
                app(TenantContext::class)->run($event->workspaceId, function () use ($event): void {
                    if ($event->to === OrderStatus::Cancelled) {
                        app(PaymentLinks::class)->cancelForOrder($event->orderId);
                    } elseif ($event->to === OrderStatus::Confirmed) {
                        $settings = PaymentsSettings::current();
                        if ($settings->prepaid_enabled && $settings->prepaid_on_confirm) {
                            OfferPrepaid::dispatch($event->orderId);
                        }
                    }
                });
            }
        });
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'payments');
        app(PersonalDataRegistry::class)->register(DepositsPersonalData::class);

        if ($this->app->runningInConsole()) {
            $this->commands([TickCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('payments:tick')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('payments:tick'));
        });
    }
}
