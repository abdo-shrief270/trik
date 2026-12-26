<?php

declare(strict_types=1);

namespace Modules\Billing;

use App\Support\Billing\BillingGate;
use App\Support\Features\WorkspacePlans;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Scheduling\Overlap;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Billing\Application\AccessCache;
use Modules\Billing\Application\BillingCurrencies;
use Modules\Billing\Application\DecidedOrders;
use Modules\Billing\Application\FeaturePlans;
use Modules\Billing\Application\UsageListener;
use Modules\Billing\Infrastructure\Console\CurrencyFollowCountryCommand;
use Modules\Billing\Infrastructure\Console\CycleCommand;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Workspaces\Application\Events\WorkspaceCountryChanged;

/** Billing (#147–#153, #149, #292, #371): plans, the usage meter, trials, invoices, payments, the export on exit. */
final class BillingServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'billing.subscription.view' => 'See the plan, usage, invoices and payment methods',
            'billing.subscription.manage' => 'Choose, change, cancel or resume the plan, pay invoices, remove payment methods (owners)',
            'billing.exports.create' => 'Export the workspace\'s orders, contacts, conversations and campaigns (owners)',
        ];
    }

    protected function registerModule(): void
    {
        $this->app->bind(BillingGate::class, AccessCache::class);
        // the plan each workspace is on, for features sold by plan (feature flags v2)
        $this->app->bind(WorkspacePlans::class, FeaturePlans::class);
        // the decisions written in this request or job (a hint for UsageListener::afterConfirmationStart; Octane-safe)
        $this->app->scoped(DecidedOrders::class);
    }

    protected function bootModule(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'billing');
        Event::listen(OrderChanged::class, [UsageListener::class, 'orderChanged']);
        // once every module has booted, so after the confirmation engine's listener (the same synchronous dispatch): a new
        // order its billing gate didn't decide was not sent for confirmation, and the overage cap counts it (#147 polish)
        $this->app->booted(static function (): void {
            Event::listen(OrderChanged::class, [UsageListener::class, 'afterConfirmationStart']);
        });
        Event::listen(WorkspaceCountryChanged::class, [BillingCurrencies::class, 'countryChanged']);
        RateLimiter::for('billing-plans', fn (Request $request) => Limit::perMinute(60)->by('billing-plans:'.$request->ip()));

        if ($this->app->runningInConsole()) {
            $this->commands([CycleCommand::class, CurrencyFollowCountryCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('billing:cycle')->hourly()->onOneServer()->withoutOverlapping(Overlap::minutes('billing:cycle'));
        });
    }
}
