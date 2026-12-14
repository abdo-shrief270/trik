<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Inbox\Http\Controllers\ConversationController;
use Modules\Inbox\Http\Controllers\ConversationMessageController;
use Modules\Inbox\Http\Controllers\ConversationOrderController;
use Modules\Inbox\Http\Controllers\RealtimeTokenController;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:inbox'])->prefix('inbox')->name('inbox.')->group(function (): void {
    Route::get('conversations', [ConversationController::class, 'index'])->middleware('can:inbox.conversations.view')->name('conversations.index');

    Route::prefix('conversations/{conversation}')->whereUuid('conversation')->name('conversations.')->group(function (): void {
        Route::get('/', [ConversationController::class, 'show'])->middleware('can:inbox.conversations.view')->name('show');
        Route::patch('/', [ConversationController::class, 'update'])->middleware('can:inbox.conversations.reply')->name('update');
        Route::post('read', [ConversationController::class, 'read'])->middleware('can:inbox.conversations.view')->name('read');
        Route::get('messages', [ConversationMessageController::class, 'index'])->middleware('can:inbox.conversations.view')->name('messages.index');
        Route::get('orders', [ConversationOrderController::class, 'index'])->middleware(['can:orders.orders.view', 'feature:orders'])->name('orders.index');
        Route::get('order-draft', [ConversationOrderController::class, 'draft'])->middleware(['can:orders.orders.create', 'feature:orders'])->name('orders.draft');
        Route::post('orders', [ConversationOrderController::class, 'store'])->middleware(['can:orders.orders.create', 'feature:orders', 'idempotency:required'])->name('orders.store');
        Route::post('messages', [ConversationMessageController::class, 'store'])->middleware(['can:inbox.conversations.reply', 'idempotency:required'])->name('messages.store');
    });
});

// Real-time connection for the current workspace (outside the inbox flag: badges arrive on the user's own channel).
Route::post('realtime/token', RealtimeTokenController::class)
    ->middleware(['auth:sanctum', 'verified.email', 'workspace', 'throttle:30,1'])->name('realtime.token');
