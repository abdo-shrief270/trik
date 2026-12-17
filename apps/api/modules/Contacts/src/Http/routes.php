<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Contacts\Http\Controllers\AttributeController;
use Modules\Contacts\Http\Controllers\ConsentController;
use Modules\Contacts\Http\Controllers\ConsentImportController;
use Modules\Contacts\Http\Controllers\ContactController;
use Modules\Contacts\Http\Controllers\ContactExportController;
use Modules\Contacts\Http\Controllers\ContactImportController;
use Modules\Contacts\Http\PublicApi\PublicContactsController;

// The contacts list and its phone search (#91): every workspace (contacts come from the inbox and orders).
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'can:contacts.contacts.view'])
    ->get('contacts', [ContactController::class, 'index'])->name('contacts.index');

// The consent ledger (#76) ships with Campaigns v1: behind the `campaigns` feature until it is released.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:campaigns'])->prefix('contacts')->name('contacts.')->group(function (): void {
    Route::post('consent/imports', [ConsentImportController::class, 'store'])->middleware(['can:contacts.consent.manage', 'idempotency:required'])->name('consent.imports.store');

    Route::prefix('{contact}')->whereUuid('contact')->group(function (): void {
        Route::get('consent', [ConsentController::class, 'show'])->middleware('can:contacts.consent.view')->name('consent.show');
        Route::put('consent', [ConsentController::class, 'update'])->middleware('can:contacts.consent.manage')->name('consent.update');
        Route::get('consent/history', [ConsentController::class, 'history'])->middleware('can:contacts.consent.view')->name('consent.history');
    });
});

// Contacts core (#73, #72, #79, #77, #55, #78): profile, edits, block list, flags, timeline, attributes, import and export.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:contacts'])->prefix('contacts')->name('contacts.')->group(function (): void {
    Route::get('attributes', [AttributeController::class, 'index'])->middleware('can:contacts.contacts.view')->name('attributes.index');
    Route::put('attributes', [AttributeController::class, 'update'])->middleware('can:contacts.attributes.manage')->name('attributes.update');

    Route::get('imports', [ContactImportController::class, 'index'])->middleware('can:contacts.contacts.import')->name('imports.index');
    Route::post('imports', [ContactImportController::class, 'store'])->middleware(['can:contacts.contacts.import', 'idempotency:required'])->name('imports.store');

    Route::get('exports', [ContactExportController::class, 'index'])->middleware('can:contacts.contacts.export')->name('exports.index');
    Route::post('exports', [ContactExportController::class, 'store'])->middleware(['can:contacts.contacts.export', 'idempotency:required'])->name('exports.store');
    Route::get('exports/{export}/download', [ContactExportController::class, 'download'])->middleware('can:contacts.contacts.export')->whereUuid('export')->name('exports.download');

    Route::prefix('{contact}')->whereUuid('contact')->group(function (): void {
        Route::get('/', [ContactController::class, 'show'])->middleware('can:contacts.contacts.view')->name('show');
        Route::patch('/', [ContactController::class, 'update'])->middleware('can:contacts.contacts.update')->name('update');
        Route::put('block', [ContactController::class, 'block'])->middleware('can:contacts.contacts.block')->name('block');
        Route::delete('block', [ContactController::class, 'unblock'])->middleware('can:contacts.contacts.block')->name('unblock');
        Route::put('flag', [ContactController::class, 'flag'])->middleware('can:contacts.contacts.update')->name('flag');
        Route::delete('flag', [ContactController::class, 'unflag'])->middleware('can:contacts.contacts.update')->name('unflag');
        Route::get('timeline', [ContactController::class, 'timeline'])->middleware('can:contacts.contacts.view')->name('timeline');
    });
});

// The public API (#284): a developer key with the scope (Developer module, `api-key`), not a member session; the
// key's own limits replace the app-wide per-IP one.
Route::prefix('public')->name('public.')->withoutMiddleware('throttle:api')->group(function (): void {
    Route::get('contacts', [PublicContactsController::class, 'index'])->middleware(['api-key:contacts:read', 'feature:contacts'])->name('contacts.index');
    Route::post('contacts', [PublicContactsController::class, 'store'])->middleware(['api-key:contacts:write', 'feature:contacts'])->name('contacts.store');
    Route::get('contacts/{contact}', [PublicContactsController::class, 'show'])->whereUuid('contact')->middleware(['api-key:contacts:read', 'feature:contacts'])->name('contacts.show');
    Route::patch('contacts/{contact}', [PublicContactsController::class, 'update'])->whereUuid('contact')->middleware(['api-key:contacts:write', 'feature:contacts'])->name('contacts.update');
});
