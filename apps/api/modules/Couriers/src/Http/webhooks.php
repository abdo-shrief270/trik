<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Couriers\Http\Controllers\WebhookController;

// Tracking webhooks (#113, #202). A seller's account: /webhooks/couriers/{provider}/{account}, checked with the account's
// own secret. The installation-wide one (the fake courier, outside production): /webhooks/couriers/{provider}.
Route::post('couriers/{provider}/{account}', [WebhookController::class, 'account'])->where('provider', '[a-z0-9_]{1,32}')->whereUuid('account')
    ->middleware('throttle:600,1')->name('couriers.webhook.account');
Route::post('couriers/{provider}', WebhookController::class)->where('provider', '[a-z0-9_]{1,32}')->middleware('throttle:600,1')->name('couriers.webhook');
