<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Addresses\Http\Controllers\CountryController;
use Modules\Addresses\Http\Controllers\DistrictController;
use Modules\Addresses\Http\Controllers\GovernorateController;
use Modules\Addresses\Http\Controllers\ParseController;

// own throttle keys (the prefix): a plain throttle:N,M counts every such route of a user together, so a busy picker
// would use up the 10-a-minute store install limit
Route::middleware(['auth:sanctum'])->prefix('addresses')->name('addresses.')->group(function (): void {
    Route::get('countries', [CountryController::class, 'index'])->name('countries');
    Route::get('regions', [CountryController::class, 'regions'])->name('regions');
    Route::get('governorates', [GovernorateController::class, 'index'])->name('governorates');
    Route::get('districts', [DistrictController::class, 'index'])->middleware('throttle:120,1,addresses-districts')->name('districts');
    Route::post('parse', ParseController::class)->middleware('throttle:120,1,addresses-parse')->name('parse');
});
