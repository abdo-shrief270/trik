<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Channels\Http\Controllers\ChatLinkController;
use Modules\Channels\Http\Controllers\SourceController;
use Modules\Channels\Http\Controllers\WebsiteButtonController;

// Click-to-chat (#139, #243): chat links, the website button, and where a conversation came from.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace'])->name('channels.')->group(function (): void {
    Route::get('chat-links', [ChatLinkController::class, 'index'])->middleware('can:channels.links.view')->name('links.index');
    Route::post('chat-links', [ChatLinkController::class, 'store'])->middleware('can:channels.links.manage')->name('links.store');
    Route::get('chat-links/{link}', [ChatLinkController::class, 'show'])->whereUuid('link')->middleware('can:channels.links.view')->name('links.show');
    Route::patch('chat-links/{link}', [ChatLinkController::class, 'update'])->whereUuid('link')->middleware('can:channels.links.manage')->name('links.update');
    Route::delete('chat-links/{link}', [ChatLinkController::class, 'destroy'])->whereUuid('link')->middleware('can:channels.links.manage')->name('links.destroy');

    Route::get('website-button', [WebsiteButtonController::class, 'show'])->middleware('can:channels.links.view')->name('button.show');
    Route::put('website-button', [WebsiteButtonController::class, 'save'])->middleware('can:channels.links.manage')->name('button.save');

    Route::get('inbox/conversations/{conversation}/source', SourceController::class)->whereUuid('conversation')
        ->middleware(['feature:inbox', 'can:inbox.conversations.view'])->name('conversation-source');
});
