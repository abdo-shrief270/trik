<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Channels\Http\Controllers\AccountController;
use Modules\Channels\Http\Controllers\ChatLinkController;
use Modules\Channels\Http\Controllers\CommentController;
use Modules\Channels\Http\Controllers\IdentityController;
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

    // More channels (WP26): accounts (Pages, Instagram accounts, website chat widgets), people, comments and their rules
    Route::prefix('channels')->group(function (): void {
        Route::get('accounts', [AccountController::class, 'index'])->middleware('can:channels.accounts.view')->name('accounts.index');
        Route::delete('accounts/{account}', [AccountController::class, 'destroy'])->whereUuid('account')->middleware('can:channels.accounts.manage')->name('accounts.destroy');
        Route::post('meta/connect', [AccountController::class, 'start'])->middleware('can:channels.accounts.manage')->name('meta.start');
        Route::post('meta/connect/{session}/authorize', [AccountController::class, 'authorize'])->whereUuid('session')->middleware('can:channels.accounts.manage')->name('meta.authorize');
        Route::post('meta/connect/{session}/accounts', [AccountController::class, 'connect'])->whereUuid('session')->middleware('can:channels.accounts.manage')->name('meta.connect');
        Route::post('web-widgets', [AccountController::class, 'storeWidget'])->middleware(['feature:webchat', 'can:channels.accounts.manage'])->name('webchat.store');
        Route::patch('web-widgets/{account}', [AccountController::class, 'updateWidget'])->whereUuid('account')->middleware(['feature:webchat', 'can:channels.accounts.manage'])->name('webchat.update');

        Route::get('identities/{identity}', [IdentityController::class, 'show'])->whereUuid('identity')->middleware('can:inbox.conversations.view')->name('identities.show');
        Route::put('identities/{identity}/contact', [IdentityController::class, 'link'])->whereUuid('identity')->middleware('can:channels.identities.link')->name('identities.link');
        Route::delete('identities/{identity}/contact', [IdentityController::class, 'unlink'])->whereUuid('identity')->middleware('can:channels.identities.link')->name('identities.unlink');

        Route::get('comments', [CommentController::class, 'index'])->middleware('can:channels.comments.view')->name('comments.index');
        Route::get('comments/{comment}', [CommentController::class, 'show'])->whereUuid('comment')->middleware('can:channels.comments.view')->name('comments.show');
        Route::patch('comments/{comment}', [CommentController::class, 'update'])->whereUuid('comment')->middleware('can:channels.comments.reply')->name('comments.update');
        Route::post('comments/{comment}/reply', [CommentController::class, 'reply'])->whereUuid('comment')->middleware(['can:channels.comments.reply', 'idempotency:required'])->name('comments.reply');
        Route::post('comments/{comment}/private-reply', [CommentController::class, 'privateReply'])->whereUuid('comment')->middleware(['can:channels.comments.reply', 'idempotency:required'])->name('comments.private-reply');
        Route::post('comments/{comment}/hide', [CommentController::class, 'hide'])->whereUuid('comment')->middleware('can:channels.comments.reply')->name('comments.hide');

        Route::get('comment-rules', [CommentController::class, 'rules'])->middleware('can:channels.comments.view')->name('comment-rules.index');
        Route::post('comment-rules', [CommentController::class, 'storeRule'])->middleware('can:channels.comments.rules')->name('comment-rules.store');
        Route::patch('comment-rules/{rule}', [CommentController::class, 'updateRule'])->whereUuid('rule')->middleware('can:channels.comments.rules')->name('comment-rules.update');
        Route::delete('comment-rules/{rule}', [CommentController::class, 'destroyRule'])->whereUuid('rule')->middleware('can:channels.comments.rules')->name('comment-rules.destroy');
    });
});
