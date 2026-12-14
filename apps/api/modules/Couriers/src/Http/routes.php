<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Couriers\Http\Controllers\SettingsController;
use Modules\Couriers\Http\Controllers\ShipmentController;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:orders'])->group(function (): void {
    Route::get('couriers/settings', [SettingsController::class, 'show'])->middleware('can:couriers.settings.view')->name('couriers.settings');
    Route::put('couriers/settings', [SettingsController::class, 'update'])->middleware('can:couriers.settings.manage')->name('couriers.settings.update');
    Route::get('orders/{order}/shipment', [ShipmentController::class, 'show'])->whereUuid('order')->middleware('can:orders.orders.view')->name('orders.shipment');
    Route::post('orders/{order}/shipment', [ShipmentController::class, 'store'])->whereUuid('order')
        ->middleware(['can:couriers.shipments.create', 'idempotency:required'])->name('orders.shipment.store');
});
