<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Contacts\Http\Controllers\ConsentController;
use Modules\Contacts\Http\Controllers\ConsentImportController;

// The consent ledger (#76) ships with Campaigns v1: behind the `campaigns` feature until it is released.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:campaigns'])->prefix('contacts')->name('contacts.')->group(function (): void {
    Route::post('consent/imports', [ConsentImportController::class, 'store'])->middleware(['can:contacts.consent.manage', 'idempotency:required'])->name('consent.imports.store');

    Route::prefix('{contact}')->whereUuid('contact')->group(function (): void {
        Route::get('consent', [ConsentController::class, 'show'])->middleware('can:contacts.consent.view')->name('consent.show');
        Route::put('consent', [ConsentController::class, 'update'])->middleware('can:contacts.consent.manage')->name('consent.update');
        Route::get('consent/history', [ConsentController::class, 'history'])->middleware('can:contacts.consent.view')->name('consent.history');
    });
});
