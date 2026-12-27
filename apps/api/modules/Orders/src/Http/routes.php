<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Orders\Http\Controllers\BoardController;
use Modules\Orders\Http\Controllers\ChangeRequestController;
use Modules\Orders\Http\Controllers\ExportController;
use Modules\Orders\Http\Controllers\OrderController;
use Modules\Orders\Http\Controllers\TrackingController;
use Modules\Orders\Http\Controllers\ViewController;
use Modules\Orders\Http\PublicApi\PublicOrdersController;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:orders'])->prefix('orders')->name('orders.')->group(function (): void {
    Route::get('/', [OrderController::class, 'index'])->middleware('can:orders.orders.view')->name('index');
    Route::get('board', [BoardController::class, 'index'])->middleware('can:orders.orders.view')->name('board');
    Route::get('by-ids', [OrderController::class, 'byIds'])->middleware('can:orders.orders.view')->name('by-ids');
    Route::get('counts', [OrderController::class, 'counts'])->middleware('can:orders.orders.view')->name('counts');
    Route::post('/', [OrderController::class, 'store'])->middleware(['can:orders.orders.create', 'idempotency:required'])->name('store');

    // CSV exports of the list and the board (W3, W5), behind `order_exports`
    Route::middleware(['feature:order_exports', 'can:orders.orders.export'])->prefix('exports')->name('exports.')->group(function (): void {
        Route::get('/', [ExportController::class, 'index'])->name('index');
        Route::post('/', [ExportController::class, 'store'])->middleware('idempotency:required')->name('store');
        Route::get('{export}/download', [ExportController::class, 'download'])->whereUuid('export')->name('download');
    });

    Route::prefix('{order}')->whereUuid('order')->group(function (): void {
        Route::get('/', [OrderController::class, 'show'])->middleware('can:orders.orders.view')->name('show');
        Route::patch('/', [OrderController::class, 'update'])->middleware('can:orders.orders.update')->name('update');
        Route::post('confirm', [OrderController::class, 'confirm'])->middleware('can:orders.orders.confirm')->name('confirm');
        Route::post('cancel', [OrderController::class, 'cancel'])->middleware('can:orders.orders.confirm')->name('cancel');
        Route::get('timeline', [OrderController::class, 'timeline'])->middleware('can:orders.orders.view')->name('timeline');
        Route::get('change-requests', [ChangeRequestController::class, 'index'])->middleware('can:orders.orders.view')->name('change-requests.index');
        Route::post('change-requests/{changeRequest}/approve', [ChangeRequestController::class, 'approve'])->whereUuid('changeRequest')
            ->middleware(['can:orders.orders.update', 'idempotency:required'])->name('change-requests.approve');
        Route::post('change-requests/{changeRequest}/reject', [ChangeRequestController::class, 'reject'])->whereUuid('changeRequest')
            ->middleware('can:orders.orders.update')->name('change-requests.reject');
    });
});

// saved views of the orders list and the confirmation board (not under orders/: `orders/views/{view}` would read as `orders/{order}/…`)
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:orders', 'can:orders.orders.view'])->prefix('order-views')->name('order-views.')->group(function (): void {
    Route::get('/', [ViewController::class, 'index'])->name('index');
    Route::post('/', [ViewController::class, 'store'])->name('store');
    Route::patch('{view}', [ViewController::class, 'update'])->whereUuid('view')->name('update');
    Route::delete('{view}', [ViewController::class, 'destroy'])->whereUuid('view')->name('destroy');
});

// The order-tracking page's data (#289): a signed token instead of a session; any site may read it (a widget).
Route::get('track/{token}', [TrackingController::class, 'show'])
    ->where('token', '[A-Za-z0-9_-]{59}')
    ->withoutMiddleware('throttle:api')->middleware(['throttle:customer-pages', 'customer-link:track,300,60'])->name('orders.track');

// The public API (#284): a developer key with the scope (Developer module, `api-key`), not a member session; the
// key's own limits replace the app-wide per-IP one.
Route::prefix('public')->name('public.')->withoutMiddleware('throttle:api')->group(function (): void {
    Route::get('orders', [PublicOrdersController::class, 'index'])->middleware(['api-key:orders:read', 'feature:orders'])->name('orders.index');
    Route::post('orders', [PublicOrdersController::class, 'store'])->middleware(['api-key:orders:write', 'feature:orders'])->name('orders.store');
    Route::get('orders/{order}', [PublicOrdersController::class, 'show'])->whereUuid('order')->middleware(['api-key:orders:read', 'feature:orders'])->name('orders.show');
    Route::patch('orders/{order}', [PublicOrdersController::class, 'update'])->whereUuid('order')->middleware(['api-key:orders:write', 'feature:orders'])->name('orders.update');
    Route::post('orders/{order}/cancel', [PublicOrdersController::class, 'cancel'])->whereUuid('order')->middleware(['api-key:orders:write', 'feature:orders'])->name('orders.cancel');
});
