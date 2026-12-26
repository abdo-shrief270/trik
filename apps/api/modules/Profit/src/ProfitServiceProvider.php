<?php

declare(strict_types=1);

namespace Modules\Profit;

use App\Support\Features\Features;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Profit\CourierFees;
use App\Support\Profit\OrderProfits;
use App\Support\Scheduling\Overlap;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Couriers\Application\Events\SettlementImported;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\OrderCostInputs;
use Modules\Profit\Application\ComputedOrderProfits;
use Modules\Profit\Application\NoCourierFees;
use Modules\Profit\Application\Recompute;
use Modules\Profit\Infrastructure\Console\BackfillCommand;
use Modules\Profit\Infrastructure\Console\TickCommand;

/**
 * True profit and ad attribution (WP25: #220–#224): product costs, ad spend (API and CSV), each order's profit, the
 * daily rollups behind the profit reports, and results per ad.
 */
final class ProfitServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        // the Couriers module binds the settled fees (#202); this is only the fallback, whichever provider registers first
        $this->app->bindIf(CourierFees::class, NoCourierFees::class);
        $this->app->bind(OrderProfits::class, ComputedOrderProfits::class); // the orders list's profit column and filter
    }

    /**
     * Finance data is for owners and admins (who hold every permission): these are deliberately not `.view`
     * permissions, so read-only and the other built-in roles don't get them. A custom role can be given them.
     */
    protected function permissions(): array
    {
        return [
            'profit.finance.read' => 'See profit, costs, ad spend and results per ad',
            'profit.costs.manage' => 'Enter product costs, exchange rates and cost settings',
            'profit.ad_spend.manage' => 'Connect ad accounts and import ad spend',
        ];
    }

    protected function bootModule(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([BackfillCommand::class, TickCommand::class]);
        }

        // any change to an order (new, status, items, address) recomputes its day, debounced (Recompute)
        // a courier settlement brings the real fees of its orders: their days again
        Event::listen(SettlementImported::class, function (SettlementImported $event): void {
            if ($event->orderIds !== [] && Features::enabled('profit', $event->workspaceId)) {
                app(Recompute::class)->orders($event->workspaceId, $event->orderIds);
            }
        });

        Event::listen(OrderChanged::class, function (OrderChanged $event): void {
            if (! Features::enabled('profit', $event->workspaceId)) {
                return;
            }
            $placed = app(TenantContext::class)->run($event->workspaceId, fn (): ?string => app(OrderCostInputs::class)->placedAt($event->orderId));
            if ($placed !== null) {
                app(Recompute::class)->order($event->workspaceId, $placed);
            }
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('profit:tick')->cron('17 */6 * * *')->onOneServer()->withoutOverlapping(Overlap::minutes('profit:tick'));
        });
    }
}
