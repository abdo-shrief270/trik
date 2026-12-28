<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Inbox\Http\Controllers\BulkController;
use Modules\Inbox\Http\Controllers\ConversationController;
use Modules\Inbox\Http\Controllers\ConversationCustomerController;
use Modules\Inbox\Http\Controllers\ConversationMergeController;
use Modules\Inbox\Http\Controllers\ConversationMessageController;
use Modules\Inbox\Http\Controllers\ConversationOrderController;
use Modules\Inbox\Http\Controllers\CountsController;
use Modules\Inbox\Http\Controllers\MentionController;
use Modules\Inbox\Http\Controllers\NoteController;
use Modules\Inbox\Http\Controllers\PresenceController;
use Modules\Inbox\Http\Controllers\QuickReplyController;
use Modules\Inbox\Http\Controllers\RealtimeTokenController;
use Modules\Inbox\Http\Controllers\SnoozeController;
use Modules\Inbox\Http\Controllers\TagController;
use Modules\Inbox\Http\Controllers\ViewController;
use Modules\Inbox\Http\PublicApi\PublicConversationsController;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:inbox'])->prefix('inbox')->name('inbox.')->group(function (): void {
    Route::get('conversations', [ConversationController::class, 'index'])->middleware('can:inbox.conversations.view')->name('conversations.index');
    Route::get('counts', CountsController::class)->middleware('can:inbox.conversations.view')->name('counts');
    Route::post('conversations/bulk', [BulkController::class, 'store'])->middleware(['can:inbox.conversations.reply', 'idempotency:required'])->name('conversations.bulk');

    Route::prefix('conversations/{conversation}')->whereUuid('conversation')->name('conversations.')->group(function (): void {
        Route::get('/', [ConversationController::class, 'show'])->middleware('can:inbox.conversations.view')->name('show');
        Route::patch('/', [ConversationController::class, 'update'])->middleware('can:inbox.conversations.reply')->name('update');
        Route::post('read', [ConversationController::class, 'read'])->middleware('can:inbox.conversations.view')->name('read');
        Route::get('messages', [ConversationMessageController::class, 'index'])->middleware('can:inbox.conversations.view')->name('messages.index');
        Route::get('orders', [ConversationOrderController::class, 'index'])->middleware(['can:orders.orders.view', 'feature:orders'])->name('orders.index');
        // the customer panel (#61): also needs contacts.contacts.view (checked in the controller)
        Route::get('customer', ConversationCustomerController::class)->middleware('can:inbox.conversations.view')->name('customer');
        Route::get('order-draft', [ConversationOrderController::class, 'draft'])->middleware(['can:orders.orders.create', 'feature:orders'])->name('orders.draft');
        Route::post('orders', [ConversationOrderController::class, 'store'])->middleware(['can:orders.orders.create', 'feature:orders', 'idempotency:required'])->name('orders.store');
        // merging two conversations of one customer across numbers (#236, the `crm` feature)
        Route::post('merge', ConversationMergeController::class)->middleware(['can:contacts.contacts.merge', 'feature:crm', 'idempotency:required'])->name('merge');
        Route::post('messages', [ConversationMessageController::class, 'store'])->middleware(['can:inbox.conversations.reply', 'idempotency:required'])->name('messages.store');
        // internal notes (#62), presence (#63), quick replies (#64), snooze (#67)
        Route::get('notes', [NoteController::class, 'index'])->middleware('can:inbox.conversations.view')->name('notes.index');
        Route::post('notes', [NoteController::class, 'store'])->middleware(['can:inbox.notes.create', 'idempotency:required'])->name('notes.store');
        Route::get('presence', [PresenceController::class, 'show'])->middleware('can:inbox.conversations.view')->name('presence.show');
        Route::post('presence', [PresenceController::class, 'store'])->middleware('can:inbox.conversations.view')->name('presence.store');
        Route::post('quick-replies/{quickReply}/render', [QuickReplyController::class, 'render'])->whereUuid('quickReply')->middleware('can:inbox.conversations.reply')->name('quick-replies.render');
        Route::post('snooze', [SnoozeController::class, 'store'])->middleware('can:inbox.conversations.reply')->name('snooze.store');
        Route::delete('snooze', [SnoozeController::class, 'destroy'])->middleware('can:inbox.conversations.reply')->name('snooze.destroy');
    });

    Route::patch('notes/{note}', [NoteController::class, 'update'])->whereUuid('note')->middleware('can:inbox.notes.create')->name('notes.update');
    Route::delete('notes/{note}', [NoteController::class, 'destroy'])->whereUuid('note')->middleware('can:inbox.notes.create')->name('notes.destroy');

    Route::get('mentions', [MentionController::class, 'index'])->middleware('can:inbox.conversations.view')->name('mentions.index');
    Route::get('mentions/unread-count', [MentionController::class, 'count'])->middleware('can:inbox.conversations.view')->name('mentions.count');
    Route::post('mentions/read', [MentionController::class, 'read'])->middleware('can:inbox.conversations.view')->name('mentions.read');

    Route::get('quick-replies', [QuickReplyController::class, 'index'])->middleware('can:inbox.conversations.reply')->name('quick-replies.index');
    Route::post('quick-replies', [QuickReplyController::class, 'store'])->middleware('can:inbox.conversations.reply')->name('quick-replies.store');
    Route::patch('quick-replies/{quickReply}', [QuickReplyController::class, 'update'])->whereUuid('quickReply')->middleware('can:inbox.conversations.reply')->name('quick-replies.update');
    Route::delete('quick-replies/{quickReply}', [QuickReplyController::class, 'destroy'])->whereUuid('quickReply')->middleware('can:inbox.conversations.reply')->name('quick-replies.destroy');

    Route::get('tags', [TagController::class, 'index'])->middleware('can:inbox.conversations.view')->name('tags.index');
    Route::post('tags', [TagController::class, 'store'])->middleware('can:inbox.tags.manage')->name('tags.store');
    Route::patch('tags/{tag}', [TagController::class, 'update'])->whereUuid('tag')->middleware('can:inbox.tags.manage')->name('tags.update');
    Route::delete('tags/{tag}', [TagController::class, 'destroy'])->whereUuid('tag')->middleware('can:inbox.tags.manage')->name('tags.destroy');

    Route::get('views', [ViewController::class, 'index'])->middleware('can:inbox.conversations.view')->name('views.index');
    Route::post('views', [ViewController::class, 'store'])->middleware('can:inbox.conversations.view')->name('views.store');
    Route::patch('views/{view}', [ViewController::class, 'update'])->whereUuid('view')->middleware('can:inbox.conversations.view')->name('views.update');
    Route::delete('views/{view}', [ViewController::class, 'destroy'])->whereUuid('view')->middleware('can:inbox.conversations.view')->name('views.destroy');
});

// Real-time connection for the current workspace (outside the inbox flag: badges arrive on the user's own channel).
Route::post('realtime/token', RealtimeTokenController::class)
    ->middleware(['auth:sanctum', 'verified.email', 'workspace', 'throttle:30,1,realtime-token'])->name('realtime.token');

// The public API (#284): a developer key with the scope (Developer module, `api-key`), not a member session; the
// key's own limits replace the app-wide per-IP one.
Route::prefix('public')->name('public.')->withoutMiddleware('throttle:api')->group(function (): void {
    Route::get('conversations', [PublicConversationsController::class, 'index'])->middleware(['api-key:conversations:read', 'feature:inbox'])->name('conversations.index');
    Route::get('conversations/{conversation}', [PublicConversationsController::class, 'show'])->whereUuid('conversation')->middleware(['api-key:conversations:read', 'feature:inbox'])->name('conversations.show');
    Route::get('conversations/{conversation}/messages', [PublicConversationsController::class, 'messages'])->whereUuid('conversation')->middleware(['api-key:messages:read', 'feature:inbox'])->name('conversations.messages');
    Route::post('conversations/{conversation}/assign', [PublicConversationsController::class, 'assign'])->whereUuid('conversation')->middleware(['api-key:conversations:write', 'feature:inbox'])->name('conversations.assign');
    Route::post('conversations/{conversation}/close', [PublicConversationsController::class, 'close'])->whereUuid('conversation')->middleware(['api-key:conversations:write', 'feature:inbox'])->name('conversations.close');
});
