<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Developer\Http\Controllers\PublicController;
use Modules\Developer\Http\Controllers\SettingsController;

// Settings → Developers (#286, #285): owners and admins (developer.api.manage).
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:developer_api', 'can:developer.api.manage'])
    ->prefix('developer')->name('developer.')->whereUuid(['key', 'subscription', 'delivery'])->group(function (): void {
        Route::get('catalog', [SettingsController::class, 'catalog'])->name('catalog');
        Route::get('keys', [SettingsController::class, 'keys'])->name('keys.index');
        Route::post('keys', [SettingsController::class, 'createKey'])->middleware('throttle:20,1')->name('keys.create');
        Route::patch('keys/{key}', [SettingsController::class, 'updateKey'])->name('keys.update');
        Route::post('keys/{key}/rotate', [SettingsController::class, 'rotateKey'])->middleware('throttle:20,1')->name('keys.rotate');
        Route::delete('keys/{key}', [SettingsController::class, 'revokeKey'])->name('keys.revoke');
        Route::get('usage', [SettingsController::class, 'usage'])->name('usage');
        Route::get('webhooks', [SettingsController::class, 'webhooks'])->name('webhooks.index');
        Route::post('webhooks', [SettingsController::class, 'createWebhook'])->middleware('throttle:20,1')->name('webhooks.create');
        Route::patch('webhooks/{subscription}', [SettingsController::class, 'updateWebhook'])->name('webhooks.update');
        Route::delete('webhooks/{subscription}', [SettingsController::class, 'deleteWebhook'])->name('webhooks.delete');
        Route::post('webhooks/{subscription}/rotate-secret', [SettingsController::class, 'rotateSecret'])->name('webhooks.rotate');
        Route::post('webhooks/{subscription}/test', [SettingsController::class, 'test'])->middleware('idempotency:required')->name('webhooks.test');
        Route::get('webhooks/{subscription}/deliveries', [SettingsController::class, 'deliveries'])->name('webhooks.deliveries');
        Route::post('webhooks/{subscription}/deliveries/{delivery}/replay', [SettingsController::class, 'replay'])->middleware('idempotency:required')->name('webhooks.replay');
    });

// The public API (#284): a developer key, not a member session. The app-wide per-IP limit is replaced by the key's own
// limits (AuthenticateApiKey: per key, per workspace, the monthly quota, and failed attempts per address).
Route::prefix('public')->name('public.')->withoutMiddleware('throttle:api')->group(function (): void {
    Route::get('openapi.json', [PublicController::class, 'openapi'])->middleware('throttle:60,1')->name('openapi');
    Route::get('me', [PublicController::class, 'me'])->middleware('api-key')->name('me');
    Route::get('hooks', [PublicController::class, 'hooks'])->middleware('api-key:webhooks:read')->name('hooks.index');
    Route::post('hooks', [PublicController::class, 'subscribe'])->middleware('api-key:webhooks:write')->name('hooks.subscribe');
    Route::delete('hooks/{hook}', [PublicController::class, 'unsubscribe'])->whereUuid('hook')->middleware('api-key:webhooks:write')->name('hooks.unsubscribe');
    Route::post('messages', [PublicController::class, 'sendMessage'])->middleware('api-key:messages:write')->name('messages.send');
    Route::post('otp', [PublicController::class, 'sendCode'])->middleware('api-key:otp:write')->name('otp.send');
    Route::post('otp/{code}/verify', [PublicController::class, 'verifyCode'])->whereUuid('code')->middleware('api-key:otp:write')->name('otp.verify');
});
