<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Media\Http\Controllers\MediaController;

// Files for conversations (#94, #65), behind the `media` flag.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:media'])->prefix('media')->name('media.')->group(function (): void {
    Route::post('/', [MediaController::class, 'store'])->middleware(['can:inbox.conversations.reply', 'idempotency:required'])->name('store');
    Route::get('{media}', [MediaController::class, 'show'])->whereUuid('media')->middleware('can:inbox.conversations.view')->name('show');
    Route::get('{media}/url', [MediaController::class, 'url'])->whereUuid('media')->middleware('can:inbox.conversations.view')->name('url');
});

// The signed link's target: no session, the signature (workspace, file, expiry) is the permission.
Route::get('media/content/{workspace}/{media}', [MediaController::class, 'content'])
    ->whereUuid(['workspace', 'media'])->middleware('signed:relative')->name('media.content');
