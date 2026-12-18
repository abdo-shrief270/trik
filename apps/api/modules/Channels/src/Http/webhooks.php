<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Channels\Http\Controllers\MetaWebhookController;

// Meta's webhook for Messenger and Instagram (WP26), under /webhooks: signed with the app secret.
Route::prefix('meta')->name('channels.webhooks.')->group(function (): void {
    Route::get('messaging', [MetaWebhookController::class, 'verify'])->name('meta.verify');
    Route::post('messaging', [MetaWebhookController::class, 'receive'])->name('meta');
});
