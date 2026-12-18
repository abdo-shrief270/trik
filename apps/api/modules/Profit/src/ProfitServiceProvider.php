<?php

declare(strict_types=1);

namespace Modules\Profit;

use App\Support\Features\Features;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Profit\CourierFees;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\OrderCostInputs;
use Modules\Profit\Application\NoCourierFees;
use Modules\Profit\Application\Recompute;
use Modules\Profit\Infrastructure\Console\TickCommand;

/**
 * True profit and ad attribution (WP25: #220–#224): product costs, ad spend (API and CSV), each order's profit, the
 * daily rollups behind the profit reports, and results per ad.
 */
final class ProfitServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        // the couriers' settlements (#202, PR #577) bind their own CourierFees when they land; until then none is known
        if (! $this->app->bound(CourierFees::class)) {
            $this->app->bind(CourierFees::class, NoCourierFees::class);
        }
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
            $this->commands([TickCommand::class]);
        }

        // any change to an order (new, status, items, address) recomputes its day, debounced (Recompute)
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
            $schedule->command('profit:tick')->cron('17 */6 * * *')->onOneServer()->withoutOverlapping();
        });
    }
}
