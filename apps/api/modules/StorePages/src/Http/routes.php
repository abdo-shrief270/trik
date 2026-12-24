<?php

declare(strict_types=1);

use App\Support\Commerce\StoreCaller;
use Illuminate\Support\Facades\Route;
use Modules\StorePages\Http\Controllers\StorePagesController;
use Modules\StorePages\Http\Middleware\AuthenticateStore;

// Trik's pages inside a store. The caller is a connected store (a store API key, or Shopify's session token), never a
// member's session: the app-wide limit per address is replaced by AuthenticateStore's, per store and per address.
Route::prefix('store-pages')->name('store-pages.')->withoutMiddleware('throttle:api')->group(function (): void {
    Route::middleware(AuthenticateStore::class.':'.StoreCaller::READ)->group(function (): void {
        Route::get('summary', [StorePagesController::class, 'summary'])->name('summary');
        Route::get('settings', [StorePagesController::class, 'settings'])->name('settings');
        Route::post('orders/lookup', [StorePagesController::class, 'lookup'])->name('orders.lookup');
    });
    Route::middleware(AuthenticateStore::class.':'.StoreCaller::WRITE)->group(function (): void {
        Route::put('settings', [StorePagesController::class, 'updateSettings'])->name('settings.update');
        Route::post('orders/{external_id}/send-again', [StorePagesController::class, 'sendAgain'])->name('orders.send-again');
        Route::post('test-message', [StorePagesController::class, 'testMessage'])->name('test-message');
    });
    Route::delete('connection', [StorePagesController::class, 'disconnect'])->middleware(AuthenticateStore::class.':'.StoreCaller::LEAVE)->name('disconnect');
    Route::get('shopper/confirm-link', [StorePagesController::class, 'confirmLink'])->middleware(AuthenticateStore::class.':'.StoreCaller::SHOPPER)->name('shopper.confirm-link');
});
