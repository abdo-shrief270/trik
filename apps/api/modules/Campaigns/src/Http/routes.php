<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Campaigns\Http\Controllers\CampaignClicksController;
use Modules\Campaigns\Http\Controllers\CampaignController;
use Modules\Campaigns\Http\PublicApi\PublicCampaignsController;

// Campaigns v1 (#123): behind the `campaigns` feature until it is released.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:campaigns'])->prefix('campaigns')->name('campaigns.')->group(function (): void {
    Route::get('/', [CampaignController::class, 'index'])->middleware('can:campaigns.campaigns.view')->name('index');
    Route::post('/', [CampaignController::class, 'store'])->middleware('can:campaigns.campaigns.create')->name('store');

    Route::prefix('{campaign}')->whereUuid('campaign')->group(function (): void {
        Route::get('/', [CampaignController::class, 'show'])->middleware('can:campaigns.campaigns.view')->name('show');
        Route::patch('/', [CampaignController::class, 'update'])->middleware('can:campaigns.campaigns.create')->name('update');
        Route::post('preview', [CampaignController::class, 'preview'])->middleware('can:campaigns.campaigns.view')->name('preview');
        Route::post('send', [CampaignController::class, 'send'])->middleware(['can:campaigns.campaigns.send', 'idempotency:required'])->name('send');
        Route::post('cancel', [CampaignController::class, 'cancel'])->middleware('can:campaigns.campaigns.cancel')->name('cancel');
        // who clicked its personal tracked links (#128)
        Route::get('failures', [CampaignController::class, 'failures'])->middleware('can:campaigns.campaigns.view')->name('failures');
        Route::get('clicks', CampaignClicksController::class)->middleware('can:campaigns.campaigns.view')->name('clicks');
        Route::post('cancel-remaining', [CampaignController::class, 'cancelRemaining'])->middleware('can:campaigns.campaigns.cancel')->name('cancel-remaining');
    });
});

// The public API (#284): a developer key with the scope (Developer module, `api-key`), not a member session; the
// key's own limits replace the app-wide per-IP one.
Route::prefix('public')->name('public.')->withoutMiddleware('throttle:api')->group(function (): void {
    Route::get('campaigns', [PublicCampaignsController::class, 'index'])->middleware(['api-key:campaigns:read', 'feature:campaigns'])->name('campaigns.index');
    Route::get('campaigns/{campaign}', [PublicCampaignsController::class, 'show'])->whereUuid('campaign')->middleware(['api-key:campaigns:read', 'feature:campaigns'])->name('campaigns.show');
    Route::post('campaigns/{campaign}/start', [PublicCampaignsController::class, 'start'])->whereUuid('campaign')->middleware(['api-key:campaigns:write', 'feature:campaigns'])->name('campaigns.start');
});
