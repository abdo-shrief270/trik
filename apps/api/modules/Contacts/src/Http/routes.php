<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Contacts\Http\Controllers\AttributeController;
use Modules\Contacts\Http\Controllers\ConsentController;
use Modules\Contacts\Http\Controllers\ConsentImportController;
use Modules\Contacts\Http\Controllers\ContactController;
use Modules\Contacts\Http\Controllers\ContactExportController;
use Modules\Contacts\Http\Controllers\ContactImportController;
use Modules\Contacts\Http\Controllers\DuplicateController;
use Modules\Contacts\Http\Controllers\PipelineController;
use Modules\Contacts\Http\Controllers\SegmentController;
use Modules\Contacts\Http\Controllers\TaskController;
use Modules\Contacts\Http\PublicApi\PublicContactsController;

// The contacts list and its phone search (#91): every workspace (contacts come from the inbox and orders).
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'can:contacts.contacts.view'])
    ->get('contacts', [ContactController::class, 'index'])->name('contacts.index');

// The consent ledger (#76) ships with Campaigns v1: behind the `campaigns` feature until it is released.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:campaigns'])->prefix('contacts')->name('contacts.')->group(function (): void {
    Route::get('consent/summary', [ConsentController::class, 'summary'])->middleware('can:contacts.consent.view')->name('consent.summary');
    Route::post('consent/imports', [ConsentImportController::class, 'store'])->middleware(['can:contacts.consent.manage', 'idempotency:required'])->name('consent.imports.store');

    Route::prefix('{contact}')->whereUuid('contact')->group(function (): void {
        Route::get('consent', [ConsentController::class, 'show'])->middleware('can:contacts.consent.view')->name('consent.show');
        Route::put('consent', [ConsentController::class, 'update'])->middleware('can:contacts.consent.manage')->name('consent.update');
        Route::get('consent/history', [ConsentController::class, 'history'])->middleware('can:contacts.consent.view')->name('consent.history');
    });
});

// Contacts core (#73, #72, #79, #77, #55, #78): profile, edits, block list, flags, timeline, attributes, import and export.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:contacts'])->prefix('contacts')->name('contacts.')->group(function (): void {
    Route::post('/', [ContactController::class, 'store'])->middleware(['can:contacts.contacts.update', 'idempotency:required'])->name('store');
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

// CRM depth (WP27, the `crm` feature): dynamic segments (#75, #124), the sales pipeline and lost reasons (#270, #271),
// tasks (#272), duplicate detection and merge (#273, #236).
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:crm'])->prefix('crm')->name('contacts.')->group(function (): void {
    Route::get('segments', [SegmentController::class, 'index'])->middleware('can:contacts.segments.view')->name('segments.index');
    Route::post('segments', [SegmentController::class, 'store'])->middleware(['can:contacts.segments.manage', 'idempotency:required'])->name('segments.store');
    Route::post('segments/preview', [SegmentController::class, 'preview'])->middleware('can:contacts.segments.view')->name('segments.preview');
    Route::prefix('segments/{segment}')->whereUuid('segment')->group(function (): void {
        Route::get('/', [SegmentController::class, 'show'])->middleware('can:contacts.segments.view')->name('segments.show');
        Route::patch('/', [SegmentController::class, 'update'])->middleware('can:contacts.segments.manage')->name('segments.update');
        Route::delete('/', [SegmentController::class, 'destroy'])->middleware('can:contacts.segments.manage')->name('segments.destroy');
        Route::get('contacts', [SegmentController::class, 'members'])->middleware('can:contacts.segments.view')->name('segments.members');
    });

    Route::get('pipeline', [PipelineController::class, 'show'])->middleware('can:contacts.deals.view')->name('pipeline.show');
    Route::put('pipeline/stages', [PipelineController::class, 'updateStages'])->middleware('can:contacts.pipeline.manage')->name('pipeline.stages');
    Route::put('pipeline/lost-reasons', [PipelineController::class, 'updateReasons'])->middleware('can:contacts.pipeline.manage')->name('pipeline.reasons');
    Route::get('pipeline/report', [PipelineController::class, 'report'])->middleware('can:contacts.deals.view')->name('pipeline.report');
    Route::get('deals', [PipelineController::class, 'index'])->middleware('can:contacts.deals.view')->name('deals.index');
    Route::post('deals', [PipelineController::class, 'store'])->middleware(['can:contacts.deals.manage', 'idempotency:required'])->name('deals.store');
    Route::prefix('deals/{deal}')->whereUuid('deal')->group(function (): void {
        Route::get('/', [PipelineController::class, 'showDeal'])->middleware('can:contacts.deals.view')->name('deals.show');
        Route::patch('/', [PipelineController::class, 'updateDeal'])->middleware('can:contacts.deals.manage')->name('deals.update');
        Route::delete('/', [PipelineController::class, 'destroyDeal'])->middleware('can:contacts.deals.manage')->name('deals.destroy');
        Route::post('move', [PipelineController::class, 'move'])->middleware('can:contacts.deals.manage')->name('deals.move');
    });

    Route::get('tasks', [TaskController::class, 'index'])->middleware('can:contacts.tasks.view')->name('tasks.index');
    Route::post('tasks', [TaskController::class, 'store'])->middleware(['can:contacts.tasks.manage', 'idempotency:required'])->name('tasks.store');
    Route::get('tasks/{task}', [TaskController::class, 'show'])->middleware('can:contacts.tasks.view')->whereUuid('task')->name('tasks.show');
    Route::patch('tasks/{task}', [TaskController::class, 'update'])->middleware('can:contacts.tasks.manage')->whereUuid('task')->name('tasks.update');

    Route::get('duplicates', [DuplicateController::class, 'index'])->middleware('can:contacts.contacts.merge')->name('duplicates.index');
    Route::post('duplicates/scan', [DuplicateController::class, 'scan'])->middleware('can:contacts.contacts.merge')->name('duplicates.scan');
    Route::post('duplicates/{pair}/dismiss', [DuplicateController::class, 'dismiss'])->middleware('can:contacts.contacts.merge')->whereUuid('pair')->name('duplicates.dismiss');
    Route::get('merges', [DuplicateController::class, 'merges'])->middleware('can:contacts.contacts.merge')->name('merges.index');
    Route::post('merges/{merge}/undo', [DuplicateController::class, 'undo'])->middleware('can:contacts.contacts.merge')->whereUuid('merge')->name('merges.undo');
});

// a customer's duplicates and merging another customer into them (#273)
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:crm'])->prefix('contacts')->name('contacts.')->group(function (): void {
    Route::prefix('{contact}')->whereUuid('contact')->group(function (): void {
        Route::get('duplicates', [DuplicateController::class, 'forContact'])->middleware('can:contacts.contacts.merge')->name('duplicates.contact');
        Route::post('merge', [DuplicateController::class, 'merge'])->middleware(['can:contacts.contacts.merge', 'idempotency:required'])->name('merge');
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
