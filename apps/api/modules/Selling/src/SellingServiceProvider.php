<?php

declare(strict_types=1);

namespace Modules\Selling;

use App\Support\Contacts\ContactMergeSteps;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Selling\Application\Listeners;
use Modules\Selling\Application\SellingMergeStep;
use Modules\Selling\Application\SellingPersonalData;
use Modules\Selling\Infrastructure\Console\StockAlertsCommand;
use Modules\WhatsApp\Application\Events\MessageReceived;

/**
 * Selling in chat (WP23): the in-chat cart and checkout, discounts, shipping rates, receipts, one-tap re-order,
 * stock-aware replies and back-in-stock alerts, on top of Commerce's catalogue. Behind the `chat_commerce` flag.
 */
final class SellingServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'selling.carts.manage' => 'Fill a customer\'s cart in chat, check it out, send receipts, re-orders and stock alerts',
            'selling.settings.view' => 'See the discounts, shipping rates and selling settings',
            'selling.settings.manage' => 'Manage discounts, shipping rates and selling settings',
        ];
    }

    protected function bootModule(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'selling');
        Event::listen(MessageReceived::class, [Listeners::class, 'messageReceived']);
        Event::listen(OrderChanged::class, [Listeners::class, 'orderChanged']);
        app(PersonalDataRegistry::class)->register(SellingPersonalData::class);
        app(ContactMergeSteps::class)->register('selling', SellingMergeStep::class); // a customer merge (#273)

        if ($this->app->runningInConsole()) {
            $this->commands([StockAlertsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('selling:stock-alerts')->everyFiveMinutes()->onOneServer()->withoutOverlapping(Overlap::minutes('selling:stock-alerts'));
        });
    }
}
