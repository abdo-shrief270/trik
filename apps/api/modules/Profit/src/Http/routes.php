<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Profit\Http\Controllers\AdAccountController;
use Modules\Profit\Http\Controllers\AdSpendController;
use Modules\Profit\Http\Controllers\FxRateController;
use Modules\Profit\Http\Controllers\OrderProfitController;
use Modules\Profit\Http\Controllers\ProductCostController;
use Modules\Profit\Http\Controllers\SettingsController;

// True profit (#220, #221): settings, product costs, exchange rates and each order's profit. Owners and admins.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:profit'])->prefix('profit')->name('profit.')->group(function (): void {
    Route::get('settings', [SettingsController::class, 'show'])->middleware('can:profit.finance.read')->name('settings.show');
    Route::put('settings', [SettingsController::class, 'update'])->middleware('can:profit.costs.manage')->name('settings.update');

    Route::get('product-costs', [ProductCostController::class, 'index'])->middleware('can:profit.finance.read')->name('costs.index');
    Route::post('product-costs', [ProductCostController::class, 'store'])->middleware(['can:profit.costs.manage', 'idempotency:required'])->name('costs.store');
    Route::post('product-costs/import', [ProductCostController::class, 'import'])->middleware(['can:profit.costs.manage', 'idempotency:required', 'throttle:10,1'])->name('costs.import');
    Route::delete('product-costs/{cost}', [ProductCostController::class, 'destroy'])->whereUuid('cost')->middleware('can:profit.costs.manage')->name('costs.destroy');

    Route::get('fx-rates', [FxRateController::class, 'index'])->middleware('can:profit.finance.read')->name('rates.index');
    Route::put('fx-rates', [FxRateController::class, 'store'])->middleware('can:profit.costs.manage')->name('rates.store');
    Route::delete('fx-rates/{currency}/{day}', [FxRateController::class, 'destroy'])->where(['currency' => '[A-Z]{3}', 'day' => '\d{4}-\d{2}-\d{2}'])->middleware('can:profit.costs.manage')->name('rates.destroy');

    Route::get('orders/{order}', [OrderProfitController::class, 'show'])->whereUuid('order')->middleware(['can:profit.finance.read', 'throttle:120,1,order-profit'])->name('orders.show');
});

// Ad spend (#222): ad accounts and imports, behind `ad_spend` too.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:profit', 'feature:ad_spend'])->prefix('profit')->name('profit.')->group(function (): void {
    Route::get('ad-accounts', [AdAccountController::class, 'index'])->middleware('can:profit.finance.read')->name('ad-accounts.index');
    Route::post('ad-accounts', [AdAccountController::class, 'store'])->middleware(['can:profit.ad_spend.manage', 'idempotency:required'])->name('ad-accounts.store');
    Route::delete('ad-accounts/{account}', [AdAccountController::class, 'destroy'])->whereUuid('account')->middleware('can:profit.ad_spend.manage')->name('ad-accounts.destroy');
    Route::post('ad-accounts/{account}/sync', [AdAccountController::class, 'sync'])->whereUuid('account')->middleware(['can:profit.ad_spend.manage', 'throttle:6,1'])->name('ad-accounts.sync');

    Route::get('ad-spend', [AdSpendController::class, 'index'])->middleware('can:profit.finance.read')->name('ad-spend.index');
    Route::post('ad-spend/import', [AdSpendController::class, 'import'])->middleware(['can:profit.ad_spend.manage', 'idempotency:required', 'throttle:10,1'])->name('ad-spend.import');
});
