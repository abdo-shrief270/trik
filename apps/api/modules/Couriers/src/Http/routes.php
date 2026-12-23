<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Couriers\Http\Controllers\AccountController;
use Modules\Couriers\Http\Controllers\HandoffController;
use Modules\Couriers\Http\Controllers\ProviderController;
use Modules\Couriers\Http\Controllers\RescueController;
use Modules\Couriers\Http\Controllers\ReturnController;
use Modules\Couriers\Http\Controllers\ScorecardController;
use Modules\Couriers\Http\Controllers\SettingsController;
use Modules\Couriers\Http\Controllers\SettlementController;
use Modules\Couriers\Http\Controllers\ShipmentController;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:orders'])->group(function (): void {
    Route::get('couriers/settings', [SettingsController::class, 'show'])->middleware('can:couriers.settings.view')->name('couriers.settings');
    Route::put('couriers/settings', [SettingsController::class, 'update'])->middleware('can:couriers.settings.manage')->name('couriers.settings.update');
    // the couriers to book with, for those who book (no settings, no accounts): keys, names, enabled, connected
    Route::get('couriers/providers', [ProviderController::class, 'index'])->middleware('can:couriers.shipments.create')->name('couriers.providers');
    Route::get('orders/{order}/shipment', [ShipmentController::class, 'show'])->whereUuid('order')->middleware('can:orders.orders.view')->name('orders.shipment');
    Route::post('orders/{order}/shipment', [ShipmentController::class, 'store'])->whereUuid('order')
        ->middleware(['can:couriers.shipments.create', 'idempotency:required'])->name('orders.shipment.store');
});

// WP20 (#202, #195, #196, #203, #204, #197): behind the `couriers` flag
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:orders', 'feature:couriers'])->group(function (): void {
    Route::get('couriers/accounts', [AccountController::class, 'index'])->middleware('can:couriers.accounts.view')->name('couriers.accounts');
    Route::post('couriers/accounts', [AccountController::class, 'store'])->middleware(['can:couriers.accounts.manage', 'idempotency:required'])->name('couriers.accounts.store');
    Route::patch('couriers/accounts/{account}', [AccountController::class, 'update'])->whereUuid('account')->middleware('can:couriers.accounts.manage')->name('couriers.accounts.update');
    Route::delete('couriers/accounts/{account}', [AccountController::class, 'destroy'])->whereUuid('account')->middleware('can:couriers.accounts.manage')->name('couriers.accounts.destroy');
    Route::post('couriers/accounts/{account}/settlements/sync', [SettlementController::class, 'sync'])->whereUuid('account')->middleware('can:couriers.settlements.manage')->name('couriers.settlements.sync');

    Route::post('couriers/handoffs', [HandoffController::class, 'store'])->middleware(['can:couriers.shipments.create', 'idempotency:required'])->name('couriers.handoffs.store');
    Route::get('couriers/handoffs/{handoff}', [HandoffController::class, 'show'])->whereUuid('handoff')->middleware('can:couriers.shipments.create')->name('couriers.handoffs.show');
    Route::post('couriers/labels', [ShipmentController::class, 'labels'])->middleware(['can:couriers.shipments.create', 'throttle:30,1'])->name('couriers.labels');
    Route::get('orders/{order}/shipment/label', [ShipmentController::class, 'label'])->whereUuid('order')->middleware('can:couriers.shipments.create')->name('orders.shipment.label');
    Route::post('orders/{order}/shipment/reschedule', [ShipmentController::class, 'reschedule'])->whereUuid('order')->middleware('can:couriers.shipments.create')->name('orders.shipment.reschedule');
    Route::post('orders/{order}/shipment/address', [ShipmentController::class, 'address'])->whereUuid('order')->middleware('can:couriers.shipments.create')->name('orders.shipment.address');
    Route::get('orders/{order}/courier-suggestion', [ShipmentController::class, 'suggestion'])->whereUuid('order')->middleware('can:orders.orders.view')->name('orders.courier_suggestion');

    Route::get('couriers/scorecard', ScorecardController::class)->middleware('can:couriers.scorecard.view')->name('couriers.scorecard');
    Route::get('couriers/settlements', [SettlementController::class, 'index'])->middleware('can:couriers.settlements.view')->name('couriers.settlements');
    Route::post('couriers/settlements', [SettlementController::class, 'store'])->middleware('can:couriers.settlements.manage')->name('couriers.settlements.store');
    Route::get('couriers/settlements/{settlement}', [SettlementController::class, 'show'])->whereUuid('settlement')->middleware('can:couriers.settlements.view')->name('couriers.settlements.show');

    Route::get('couriers/rescues', [RescueController::class, 'index'])->middleware('can:orders.orders.view')->name('couriers.rescues');

    Route::get('orders/{order}/returns', [ReturnController::class, 'forOrder'])->whereUuid('order')->middleware('can:orders.orders.view')->name('orders.returns');
    Route::post('orders/{order}/returns', [ReturnController::class, 'store'])->whereUuid('order')->middleware('can:couriers.returns.request')->name('orders.returns.store');
    Route::get('returns', [ReturnController::class, 'index'])->middleware('can:orders.orders.view')->name('returns');
    Route::get('returns/{return}', [ReturnController::class, 'show'])->whereUuid('return')->middleware('can:orders.orders.view')->name('returns.show');
    Route::get('returns/{return}/photos/{n}', [ReturnController::class, 'photo'])->whereUuid('return')->where('n', '[1-5]')->middleware('can:orders.orders.view')->name('returns.photo');
    foreach (['approve', 'reject', 'cancel', 'pickup', 'receive', 'resolve'] as $action) {
        Route::post("returns/{return}/{$action}", [ReturnController::class, $action])->whereUuid('return')->middleware('can:couriers.returns.manage')->name("returns.{$action}");
    }
});
