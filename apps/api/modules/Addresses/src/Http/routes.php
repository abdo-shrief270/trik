<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Addresses\Http\Controllers\DistrictController;
use Modules\Addresses\Http\Controllers\GovernorateController;
use Modules\Addresses\Http\Controllers\ParseController;

Route::middleware(['auth:sanctum'])->prefix('addresses')->name('addresses.')->group(function (): void {
    Route::get('governorates', [GovernorateController::class, 'index'])->name('governorates');
    Route::get('districts', [DistrictController::class, 'index'])->middleware('throttle:120,1')->name('districts');
    Route::post('parse', ParseController::class)->middleware('throttle:120,1')->name('parse');
});
