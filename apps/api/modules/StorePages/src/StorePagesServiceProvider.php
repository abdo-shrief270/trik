<?php

declare(strict_types=1);

namespace Modules\StorePages;

use App\Support\Commerce\StoreCallerResolver;
use App\Support\Modules\ModuleServiceProvider;
use Modules\StorePages\Http\Middleware\AuthenticateStore;

/** Trik's pages inside the store itself: the API behind the WooCommerce plugin and the Shopify app. */
final class StorePagesServiceProvider extends ModuleServiceProvider
{
    protected function registerModule(): void
    {
        $this->app->when(AuthenticateStore::class)->needs('$resolvers')->giveTagged(StoreCallerResolver::TAG);
    }
}
