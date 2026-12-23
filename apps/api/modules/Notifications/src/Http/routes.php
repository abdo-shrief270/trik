<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Notifications\Http\Controllers\NotificationController;

// Your own notifications (W64) and choices (S1), behind the `notifications` flag. No route permission: each person
// reads and changes only their own.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:notifications'])->prefix('notifications')->name('notifications.')->group(function (): void {
    Route::get('/', [NotificationController::class, 'index'])->name('index');
    Route::get('unread-count', [NotificationController::class, 'unreadCount'])->name('unread-count');
    Route::post('read', [NotificationController::class, 'read'])->middleware('throttle:60,1,notifications-read')->name('read');
    Route::get('preferences', [NotificationController::class, 'preferences'])->name('preferences');
    Route::put('preferences', [NotificationController::class, 'updatePreferences'])->middleware('throttle:30,1,notifications-preferences')->name('preferences.update');
});
