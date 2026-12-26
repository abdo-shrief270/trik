<?php

declare(strict_types=1);

namespace Modules\Orders;

use App\Support\Contacts\ContactMergeSteps;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderChangeRequests;
use Modules\Orders\Application\OrdersMergeStep;
use Modules\Orders\Application\OrdersPersonalData;
use Modules\Orders\Infrastructure\Console\ExpireExportsCommand;

/** Orders from every source in one shape, the order card in chat, confirm / cancel, address fixes, changes in chat. */
final class OrdersServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'orders.orders.view' => 'See orders and their timeline',
            'orders.orders.create' => 'Create orders from chat',
            'orders.orders.update' => 'Fix addresses, edit notes and approve customers\' changes on orders',
            'orders.orders.confirm' => 'Confirm and cancel orders',
            'orders.orders.export' => 'Export orders and the confirmation board as CSV',
        ];
    }

    protected function bootModule(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'orders');
        // its part of a customer merge (#273)
        app(ContactMergeSteps::class)->register('orders', OrdersMergeStep::class);
        app(PersonalDataRegistry::class)->register(OrdersPersonalData::class);

        if ($this->app->runningInConsole()) {
            $this->commands([ExpireExportsCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('orders:expire-exports')->hourly()->onOneServer()->withoutOverlapping(Overlap::minutes('orders:expire-exports'));
        });

        // a change can't apply to an order that shipped or closed: its open request is cancelled (#111)
        Event::listen(OrderChanged::class, function (OrderChanged $event): void {
            if ($event->change === 'status_changed' && $event->to !== null && ! ManageOrder::editable($event->to)) {
                app(OrderChangeRequests::class)->cancelForOrder($event->orderId, 'order_'.$event->to->value);
            }
        });
    }
}
