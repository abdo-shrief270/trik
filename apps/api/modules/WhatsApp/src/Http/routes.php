<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\WhatsApp\Http\Controllers\ManagedTemplateController;
use Modules\WhatsApp\Http\Controllers\MessageController;
use Modules\WhatsApp\Http\Controllers\NumberController;
use Modules\WhatsApp\Http\Controllers\OnboardingController;
use Modules\WhatsApp\Http\Controllers\TemplateController;
use Modules\WhatsApp\Http\Controllers\TemplateLibraryController;
use Modules\WhatsApp\Http\Controllers\TestNumberController;
use Modules\WhatsApp\Http\PublicApi\PublicTemplatesController;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace'])->prefix('whatsapp')->name('whatsapp.')->group(function (): void {
    Route::get('numbers', [NumberController::class, 'index'])->middleware('can:whatsapp.numbers.view')->name('numbers.index');
    Route::post('numbers', [NumberController::class, 'store'])->middleware('can:whatsapp.numbers.manage')->name('numbers.store');

    Route::patch('numbers/{number}', [NumberController::class, 'update'])->whereUuid('number')->middleware('can:whatsapp.numbers.manage')->name('numbers.update');
    Route::delete('numbers/{number}', [NumberController::class, 'destroy'])->whereUuid('number')->middleware('can:whatsapp.numbers.manage')->name('numbers.destroy');
    Route::prefix('numbers/{number}')->whereUuid('number')->group(function (): void {
        Route::get('templates', [TemplateController::class, 'index'])->middleware('can:whatsapp.templates.view')->name('templates.index');
        Route::post('templates', [TemplateController::class, 'store'])->middleware(['can:whatsapp.templates.manage', 'idempotency:required'])->name('templates.store');
        Route::delete('templates/{name}', [TemplateController::class, 'destroy'])->middleware(['can:whatsapp.templates.manage', 'idempotency:required'])->name('templates.destroy');
        Route::get('messages', [MessageController::class, 'index'])->middleware('can:whatsapp.messages.view')->name('messages.index');
        Route::post('messages', [MessageController::class, 'store'])->middleware(['can:whatsapp.messages.send', 'idempotency:required'])->name('messages.store');
        // number health (#54) and the connection check (#48)
        Route::get('health', [NumberController::class, 'health'])->middleware('can:whatsapp.numbers.view')->name('numbers.health');
        Route::post('health', [NumberController::class, 'refreshHealth'])->middleware('can:whatsapp.numbers.manage')->name('numbers.health.refresh');
        // a health alert hidden for the caller only (stored server-side)
        Route::post('alerts/{alert}/dismiss', [NumberController::class, 'dismissAlert'])->whereUuid('alert')->middleware('can:whatsapp.numbers.view')->name('numbers.alerts.dismiss');
        // the seller's own Meta app: added, replaced (token, secret) or moved to; a new verify token. No idempotency keys: a
        // repeat changes nothing, and the stored answer would keep the verify token
        Route::middleware(['can:whatsapp.numbers.manage', 'feature:own_meta_app'])->group(function (): void {
            Route::put('own-app', [NumberController::class, 'updateOwnApp'])->name('numbers.own-app.update');
            Route::post('own-app/callback', [NumberController::class, 'renewOwnAppCallback'])->name('numbers.own-app.callback');
        });
        Route::post('test-message', [NumberController::class, 'testMessage'])->middleware(['can:whatsapp.numbers.manage', 'idempotency:required'])->name('numbers.test-message');
    });

    // in-app onboarding (#48, #330)
    Route::middleware('feature:whatsapp_onboarding')->group(function (): void {
        Route::post('onboarding', [OnboardingController::class, 'store'])->middleware(['can:whatsapp.numbers.manage', 'idempotency:required'])->name('onboarding.store');
        Route::get('onboarding/{onboarding}', [OnboardingController::class, 'show'])->whereUuid('onboarding')->middleware('can:whatsapp.numbers.manage')->name('onboarding.show');
        Route::post('onboarding/{onboarding}/complete', [OnboardingController::class, 'complete'])->whereUuid('onboarding')->middleware(['can:whatsapp.numbers.manage', 'idempotency:required'])->name('onboarding.complete');
    });

    // the test number (#268)
    Route::post('test-number', [TestNumberController::class, 'store'])->middleware(['can:whatsapp.numbers.manage', 'idempotency:required'])->name('test-number.store');
    Route::post('test-number/inbound', [TestNumberController::class, 'inbound'])->middleware(['can:whatsapp.numbers.manage', 'idempotency:required'])->name('test-number.inbound');

    // the template manager (#52) and library (#53); a submit or delete reaches the provider: Idempotency-Key required
    Route::get('templates', [ManagedTemplateController::class, 'index'])->middleware('can:whatsapp.templates.view')->name('managed-templates.index');
    Route::post('templates', [ManagedTemplateController::class, 'store'])->middleware(['can:whatsapp.templates.manage', 'idempotency:required'])->name('managed-templates.store');
    Route::prefix('templates/{template}')->whereUuid('template')->group(function (): void {
        Route::get('/', [ManagedTemplateController::class, 'show'])->middleware('can:whatsapp.templates.view')->name('managed-templates.show');
        Route::patch('/', [ManagedTemplateController::class, 'update'])->middleware('can:whatsapp.templates.manage')->name('managed-templates.update');
        Route::delete('/', [ManagedTemplateController::class, 'destroy'])->middleware(['can:whatsapp.templates.manage', 'idempotency:required'])->name('managed-templates.destroy');
        Route::post('submit', [ManagedTemplateController::class, 'submit'])->middleware(['can:whatsapp.templates.manage', 'idempotency:required'])->name('managed-templates.submit');
    });
    Route::get('template-library', [TemplateLibraryController::class, 'index'])->middleware('can:whatsapp.templates.view')->name('template-library.index');
    Route::post('template-library/{key}/use', [TemplateLibraryController::class, 'use'])->where('key', '[a-z_]{1,60}\.(ar_eg|ar_gulf|en)')->middleware(['can:whatsapp.templates.manage', 'idempotency:required'])->name('template-library.use');
});

// The public API (#284): a developer key with the scope (Developer module, `api-key`), not a member session; the
// key's own limits replace the app-wide per-IP one.
Route::prefix('public')->name('public.')->withoutMiddleware('throttle:api')->group(function (): void {
    Route::get('templates', [PublicTemplatesController::class, 'index'])->middleware('api-key:templates:read')->name('templates.index');
});
