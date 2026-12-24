<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\WhatsApp\Http\Controllers\WebhookController;

Route::prefix('whatsapp')->name('whatsapp.webhooks.')->group(function (): void {
    Route::get('meta_cloud', [WebhookController::class, 'metaVerify'])->name('meta.verify');
    Route::post('meta_cloud', [WebhookController::class, 'meta'])->name('meta');
    // a seller's own Meta app: its own address, verify token and app secret
    Route::get('meta_app/{app}', [WebhookController::class, 'ownAppVerify'])->whereUuid('app')->name('meta-app.verify');
    Route::post('meta_app/{app}', [WebhookController::class, 'ownApp'])->whereUuid('app')->name('meta-app');
    Route::post('{provider}/{number}', [WebhookController::class, 'perNumber'])
        ->whereIn('provider', ['360dialog', 'fake', 'lab'])
        ->whereUuid('number')
        ->name('number');
});
