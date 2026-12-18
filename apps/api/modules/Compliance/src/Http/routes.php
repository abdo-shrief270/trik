<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Compliance\Http\Controllers\PrivacyRequestController;
use Modules\Compliance\Http\Controllers\RetentionController;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace'])->prefix('compliance')->name('compliance.')->group(function (): void {
    Route::get('requests', [PrivacyRequestController::class, 'index'])->middleware('can:compliance.requests.view')->name('requests.index');
    // a customer's own request (#293): behind `data_requests` until the screens ship
    Route::post('requests', [PrivacyRequestController::class, 'store'])
        ->middleware(['feature:data_requests', 'can:compliance.requests.create', 'throttle:30,1,compliance-requests', 'idempotency:required'])->name('requests.store');
    Route::get('requests/{privacyRequest}/export', [PrivacyRequestController::class, 'export'])
        ->whereUuid('privacyRequest')->middleware(['can:compliance.requests.export', 'throttle:30,1'])->name('requests.export');

    // retention (#294): behind `retention`
    Route::middleware('feature:retention')->group(function (): void {
        Route::get('retention', [RetentionController::class, 'show'])->middleware('can:compliance.retention.view')->name('retention.show');
        Route::put('retention', [RetentionController::class, 'update'])->middleware('can:compliance.retention.manage')->name('retention.update');
    });
});
