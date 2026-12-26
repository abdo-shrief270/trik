<?php

declare(strict_types=1);

use App\Support\Http\Idempotency;
use Illuminate\Support\Facades\Route;
use Modules\Selling\Http\Controllers\CartController;
use Modules\Selling\Http\Controllers\OrderFormController;
use Modules\Selling\Http\Controllers\SellingController;

// Selling in chat (WP23). Behind `chat_commerce` (404 where off).
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:chat_commerce'])->group(function (): void {
    // a conversation's cart and checkout (#214, #216), re-order (#218), stock answers and alerts (#219, #199)
    Route::prefix('inbox/conversations/{conversation}')->whereUuid('conversation')->middleware('can:selling.carts.manage')->name('selling.conversation.')->group(function (): void {
        Route::get('cart', [CartController::class, 'show'])->name('cart.show');
        Route::patch('cart', [CartController::class, 'update'])->name('cart.update');
        Route::delete('cart', [CartController::class, 'destroy'])->name('cart.destroy');
        Route::post('cart/items', [CartController::class, 'add'])->middleware('idempotency:required')->name('cart.items.add');
        Route::patch('cart/items/{line}', [CartController::class, 'setQuantity'])->whereUuid('line')->name('cart.items.update');
        Route::post('cart/checkout', [CartController::class, 'checkout'])->middleware(['can:orders.orders.create', 'idempotency:required'])->name('cart.checkout');
        Route::post('cart/send', [CartController::class, 'send'])->middleware(['can:whatsapp.messages.send', 'idempotency:required'])->name('cart.send');
        Route::post('cart/checkout-link', [CartController::class, 'checkoutLink'])->middleware('idempotency:required')->name('cart.checkout_link');
        Route::get('reorder', [CartController::class, 'reorderPreview'])->name('reorder.preview');
        Route::post('reorder', [CartController::class, 'reorder'])->middleware('idempotency:required')->name('reorder.start');
        Route::post('stock-reply', [CartController::class, 'stockReply'])->middleware(['can:whatsapp.messages.send', 'idempotency:required'])->name('stock_reply');
        Route::post('stock-alerts', [CartController::class, 'subscribe'])->middleware('idempotency:required')->name('stock_alerts.create');
    });

    Route::prefix('selling')->name('selling.')->group(function (): void {
        Route::get('settings', [SellingController::class, 'settings'])->middleware('can:selling.settings.view')->name('settings.show');
        Route::put('settings', [SellingController::class, 'updateSettings'])->middleware('can:selling.settings.manage')->name('settings.update');

        Route::get('discounts', [SellingController::class, 'discounts'])->middleware('can:selling.settings.view')->name('discounts.index');
        Route::post('discounts', [SellingController::class, 'storeDiscount'])->middleware(['can:selling.settings.manage', 'idempotency:required'])->name('discounts.store');
        Route::patch('discounts/{discount}', [SellingController::class, 'updateDiscount'])->whereUuid('discount')->middleware('can:selling.settings.manage')->name('discounts.update');
        Route::delete('discounts/{discount}', [SellingController::class, 'destroyDiscount'])->whereUuid('discount')->middleware('can:selling.settings.manage')->name('discounts.destroy');

        Route::get('shipping-rates', [SellingController::class, 'rates'])->middleware('can:selling.settings.view')->name('shipping_rates.index');
        Route::post('shipping-rates', [SellingController::class, 'storeRate'])->middleware(['can:selling.settings.manage', 'idempotency:required'])->name('shipping_rates.store');
        Route::patch('shipping-rates/{rate}', [SellingController::class, 'updateRate'])->whereUuid('rate')->middleware('can:selling.settings.manage')->name('shipping_rates.update');
        Route::delete('shipping-rates/{rate}', [SellingController::class, 'destroyRate'])->whereUuid('rate')->middleware('can:selling.settings.manage')->name('shipping_rates.destroy');
        Route::post('shipping/quote', [SellingController::class, 'quote'])->middleware('can:selling.carts.manage')->name('shipping.quote');

        Route::get('stock-alerts', [SellingController::class, 'alerts'])->middleware('can:selling.carts.manage')->name('stock_alerts.index');
        Route::post('stock-alerts/{alert}/cancel', [SellingController::class, 'cancelAlert'])->whereUuid('alert')->middleware('can:selling.carts.manage')->name('stock_alerts.cancel');
        Route::get('products/{product}/availability', [SellingController::class, 'availability'])->whereUuid('product')->middleware('can:commerce.catalog.view')->name('products.availability');
    });

    // an order's receipt (#217) and stock check at confirmation (#199)
    Route::get('orders/{order}/receipt', [SellingController::class, 'receipt'])->whereUuid('order')->middleware('can:orders.orders.view')->name('selling.orders.receipt');
    Route::post('orders/{order}/receipt', [SellingController::class, 'sendReceipt'])->whereUuid('order')->middleware(['can:selling.carts.manage', 'can:whatsapp.messages.send', 'idempotency:required'])->name('selling.orders.receipt.send');
    Route::get('orders/{order}/stock', [SellingController::class, 'orderStock'])->whereUuid('order')->middleware('can:orders.orders.view')->name('selling.orders.stock');
});

// The order form inside a chat (#112): where the inbox and orders are, with or without selling in chat (then lines and the
// delivery fee are typed).
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:inbox', 'feature:orders', 'can:orders.orders.create'])
    ->prefix('inbox/conversations/{conversation}/order-form')->whereUuid('conversation')->name('selling.order_form.')->group(function (): void {
        Route::get('/', [OrderFormController::class, 'show'])->name('show');
        // reads only: nothing to replay, and its answers must not fill the store of idempotent writes
        Route::post('quote', [OrderFormController::class, 'quote'])->withoutMiddleware(Idempotency::class)->middleware('throttle:120,1,order-form-quote')->name('quote');
        Route::post('/', [OrderFormController::class, 'store'])->middleware('idempotency:required')->name('store');
    });
