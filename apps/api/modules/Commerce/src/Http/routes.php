<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Commerce\Http\Controllers\CatalogController;
use Modules\Commerce\Http\Controllers\DeveloperController;
use Modules\Commerce\Http\Controllers\SheetsController;
use Modules\Commerce\Http\Controllers\ShopifyPageController;
use Modules\Commerce\Http\Controllers\StoreApiController;
use Modules\Commerce\Http\Controllers\StoreController;
use Modules\Commerce\Http\Controllers\WooCommerceController;
use Modules\Commerce\Http\Controllers\WooCommercePluginController;
use Modules\Commerce\Http\Middleware\AuthenticateShopifyStaff;
use Modules\Commerce\Http\Middleware\AuthenticateStoreKey;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:commerce'])->prefix('commerce')->name('commerce.')->group(function (): void {
    Route::get('stores', [StoreController::class, 'index'])->middleware('can:commerce.stores.view')->name('stores.index');
    Route::post('shopify/install', [StoreController::class, 'installShopify'])->middleware(['can:commerce.stores.manage', 'throttle:10,1'])->name('shopify.install');
    Route::post('shopify/claim', [StoreController::class, 'claimShopify'])->middleware(['can:commerce.stores.manage', 'throttle:10,1'])->name('shopify.claim');
    Route::post('shopify/link', [StoreController::class, 'linkShopify'])->middleware(['feature:store_pages', 'can:commerce.stores.manage', 'throttle:10,1'])->name('shopify.link');
    Route::post('easyorders/install', [StoreController::class, 'installEasyOrders'])->middleware(['can:commerce.stores.manage', 'throttle:10,1'])->name('easyorders.install');

    // WooCommerce (#118)
    Route::middleware(['feature:commerce_woocommerce', 'can:commerce.stores.manage', 'throttle:10,1'])->prefix('woocommerce')->name('woocommerce.')->group(function (): void {
        Route::post('connect', [WooCommerceController::class, 'connect'])->name('connect');
        Route::post('authorize', [WooCommerceController::class, 'authorize'])->name('authorize');
        // the WordPress plugin's one button: the member approves here, the shop's server swaps the code below
        Route::post('plugin/approve', [WooCommercePluginController::class, 'approve'])->middleware('feature:store_pages')->name('plugin.approve');
    });

    // Google Sheets (#120)
    Route::post('sheets/connect', [SheetsController::class, 'connect'])->middleware(['feature:commerce_sheets', 'can:commerce.stores.manage', 'throttle:10,1'])->name('sheets.connect');

    // Custom stores (#121)
    Route::post('custom/stores', [DeveloperController::class, 'createStore'])->middleware(['feature:commerce_custom', 'can:commerce.stores.manage', 'throttle:10,1'])->name('custom.create');

    Route::prefix('stores/{store}')->whereUuid('store')->name('stores.')->group(function (): void {
        Route::patch('/', [StoreController::class, 'update'])->middleware('can:commerce.stores.manage')->name('update');
        Route::delete('/', [StoreController::class, 'destroy'])->middleware('can:commerce.stores.manage')->name('destroy');
        Route::post('backfill', [StoreController::class, 'backfill'])->middleware(['can:commerce.stores.manage', 'idempotency:required'])->name('backfill');
        Route::put('sheet', [SheetsController::class, 'setUp'])->middleware(['feature:commerce_sheets', 'can:commerce.stores.manage'])->name('sheet');

        // API keys and outbound webhooks (#121): any store whose connector is switched on (DeveloperController)
        Route::middleware('can:commerce.stores.manage')->group(function (): void {
            Route::get('api-keys', [DeveloperController::class, 'keys'])->name('keys.index');
            Route::post('api-keys', [DeveloperController::class, 'createKey'])->name('keys.create');
            Route::post('api-keys/{key}/rotate', [DeveloperController::class, 'rotateKey'])->name('keys.rotate');
            Route::delete('api-keys/{key}', [DeveloperController::class, 'revokeKey'])->name('keys.revoke');
            Route::get('webhooks', [DeveloperController::class, 'webhooks'])->name('webhooks.index');
            Route::post('webhooks', [DeveloperController::class, 'createWebhook'])->name('webhooks.create');
            Route::patch('webhooks/{endpoint}', [DeveloperController::class, 'updateWebhook'])->name('webhooks.update');
            Route::delete('webhooks/{endpoint}', [DeveloperController::class, 'deleteWebhook'])->name('webhooks.delete');
            Route::post('webhooks/{endpoint}/rotate-secret', [DeveloperController::class, 'rotateSecret'])->name('webhooks.rotate');
            Route::post('webhooks/{endpoint}/test', [DeveloperController::class, 'test'])->middleware('idempotency:required')->name('webhooks.test');
            Route::get('webhooks/{endpoint}/deliveries', [DeveloperController::class, 'deliveries'])->name('webhooks.deliveries');
            Route::post('webhooks/{endpoint}/deliveries/{delivery}/replay', [DeveloperController::class, 'replay'])->middleware('idempotency:required')->name('webhooks.replay');
        });
    });
});

// The WordPress plugin swaps its one-time code, server to server: no member and no key yet, the code and its verifier are the
// proof (PluginConnect). The flags are checked in the workspace that approved.
Route::post('commerce/woocommerce/plugin/connect', [WooCommercePluginController::class, 'exchange'])->middleware('throttle:20,1')->name('commerce.woocommerce.plugin.connect');

// Trik's page inside the Shopify admin, while its shop is being linked: Shopify's token, never a member's session
Route::prefix('shopify-page')->name('shopify-page.')->middleware(AuthenticateShopifyStaff::class)->group(function (): void {
    Route::get('session', [ShopifyPageController::class, 'session'])->name('session');
    Route::post('link', [ShopifyPageController::class, 'link'])->middleware('throttle:10,1')->name('link');
    Route::post('link/finish', [ShopifyPageController::class, 'finish'])->middleware('throttle:10,1')->name('link.finish');
});

// The store API (#121): a store API key, not a member session. The app-wide per-IP limit is replaced by the key's own
// limits (AuthenticateStoreKey: per key, per workspace, and failed attempts per address).
Route::prefix('store-api')->name('store-api.')->withoutMiddleware('throttle:api')->group(function (): void {
    Route::get('ping', [StoreApiController::class, 'ping'])->middleware(AuthenticateStoreKey::class)->name('ping');
    Route::post('orders', [StoreApiController::class, 'pushOrder'])->middleware(AuthenticateStoreKey::class.':orders:write')->name('orders.push');
    Route::get('orders/{external_id}', [StoreApiController::class, 'order'])->middleware(AuthenticateStoreKey::class.':orders:read')->name('orders.show');
    Route::post('products', [StoreApiController::class, 'products'])->middleware(AuthenticateStoreKey::class.':products:write')->name('products');
    Route::post('customers', [StoreApiController::class, 'customers'])->middleware(AuthenticateStoreKey::class.':customers:write')->name('customers');
    Route::post('carts', [StoreApiController::class, 'carts'])->middleware(AuthenticateStoreKey::class.':carts:write')->name('carts');
});

// The catalogue (#119, #213): built-in products and collections; synced products to read. Selling in chat (WP23).
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:chat_commerce'])->prefix('catalog')->name('catalog.')->group(function (): void {
    Route::get('products', [CatalogController::class, 'index'])->middleware('can:commerce.catalog.view')->name('products.index');
    Route::post('products', [CatalogController::class, 'store'])->middleware(['can:commerce.catalog.manage', 'idempotency:required'])->name('products.store');
    Route::get('products/{product}', [CatalogController::class, 'show'])->whereUuid('product')->middleware('can:commerce.catalog.view')->name('products.show');
    Route::patch('products/{product}', [CatalogController::class, 'update'])->whereUuid('product')->middleware('can:commerce.catalog.manage')->name('products.update');
    Route::delete('products/{product}', [CatalogController::class, 'destroy'])->whereUuid('product')->middleware('can:commerce.catalog.manage')->name('products.destroy');
    Route::post('products/{product}/stock', [CatalogController::class, 'stock'])->whereUuid('product')->middleware(['can:commerce.catalog.manage', 'idempotency:required'])->name('products.stock');
    // small pictures of up to 20 products (#112): made by Trik, so the app's pages load nothing from a shop's site
    Route::get('pictures', [CatalogController::class, 'pictures'])->middleware(['can:commerce.catalog.view', 'throttle:120,1,catalog-pictures'])->name('pictures.index');
    Route::get('collections', [CatalogController::class, 'collections'])->middleware('can:commerce.catalog.view')->name('collections.index');
    Route::post('collections', [CatalogController::class, 'storeCollection'])->middleware(['can:commerce.catalog.manage', 'idempotency:required'])->name('collections.store');
    Route::patch('collections/{collection}', [CatalogController::class, 'updateCollection'])->whereUuid('collection')->middleware('can:commerce.catalog.manage')->name('collections.update');
    Route::delete('collections/{collection}', [CatalogController::class, 'destroyCollection'])->whereUuid('collection')->middleware('can:commerce.catalog.manage')->name('collections.destroy');
});
