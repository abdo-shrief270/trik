<?php

declare(strict_types=1);

namespace Modules\Commerce;

use App\Support\Commerce\InStockProducts;
use App\Support\Commerce\OrderStock;
use App\Support\Commerce\StoreCallerResolver;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Scheduling\Overlap;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Modules\Commerce\Application\Catalog\OrderStockCheck;
use Modules\Commerce\Application\Catalog\ProductStock;
use Modules\Commerce\Application\CommercePersonalData;
use Modules\Commerce\Application\Consent\BrowserBinding;
use Modules\Commerce\Application\Outbound\OutboundWebhookListener;
use Modules\Commerce\Application\Sheets\SheetsClient;
use Modules\Commerce\Application\StorePages\ShopifyCaller;
use Modules\Commerce\Application\StorePages\StoreKeyCaller;
use Modules\Commerce\Application\WriteBackListener;
use Modules\Commerce\Infrastructure\Console\SheetsSyncCommand;
use Modules\Commerce\Infrastructure\Console\SweepCommand;
use Modules\Commerce\Infrastructure\Sheets\FakeSheetsClient;
use Modules\Commerce\Infrastructure\Sheets\GoogleSheetsClient;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderDeliveryChanged;

/** Store connectors: Shopify (#332, #116), EasyOrders (#117), WooCommerce (#118), Google Sheets (#120), custom stores (#121). */
final class CommerceServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'commerce.stores.view' => 'See connected stores and their import status',
            'commerce.stores.manage' => 'Connect, disconnect and re-import stores',
            'commerce.catalog.view' => 'See the catalogue: built-in and synced products, stock and collections',
            'commerce.catalog.manage' => 'Add, edit and remove built-in products, their stock, and collections',
        ];
    }

    protected function registerModule(): void
    {
        // the store pages API (StorePages): who a store key speaks for
        $this->app->tag([StoreKeyCaller::class, ShopifyCaller::class], StoreCallerResolver::TAG);
    }

    protected function bootModule(): void
    {
        app(PersonalDataRegistry::class)->register(CommercePersonalData::class);
        // The consent cookies hold a random nonce (only its hash is kept) and are read by callbacks that run without the
        // cookie middleware: never encrypted (#564 review).
        EncryptCookies::except(BrowserBinding::cookieNames());
        if (! $this->app->routesAreCached()) {
            Route::group([], $this->modulePath().'/src/Http/public.php');
        }
        Event::listen(OrderChanged::class, [WriteBackListener::class, 'orderChanged']);
        Event::listen(OrderChanged::class, [OutboundWebhookListener::class, 'orderChanged']);
        Event::listen(OrderDeliveryChanged::class, [OutboundWebhookListener::class, 'deliveryChanged']);

        // which products are in stock, for other modules (Selling's back-in-stock alerts) that never read the table
        $this->app->bind(InStockProducts::class, ProductStock::class);
        $this->app->bind(OrderStock::class, OrderStockCheck::class);

        // Google Sheets (#120): Google, or sheets kept by Trik (tests, local); resolved per use. Production always talks to
        // Google whatever GOOGLE_SHEETS_DRIVER says (the fake would let anyone "connect" a sheet that isn't theirs); the
        // System Lab's sandbox workspaces still get the fake inside GoogleSheetsClient.
        $this->app->bind(SheetsClient::class, fn (): SheetsClient => config('commerce.sheets.driver') === 'google' || $this->app->isProduction()
            ? app(GoogleSheetsClient::class) : app(FakeSheetsClient::class));

        if ($this->app->runningInConsole()) {
            $this->commands([SweepCommand::class, SheetsSyncCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('commerce:sweep')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('commerce:sweep'));
            $schedule->command('commerce:sheets-sync')->everyMinute()->onOneServer()->withoutOverlapping(Overlap::minutes('commerce:sheets-sync'));
        });
    }
}
