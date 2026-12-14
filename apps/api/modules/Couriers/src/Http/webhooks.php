<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Couriers\Http\Controllers\WebhookController;

// Tracking webhooks (#113): /webhooks/couriers/{provider}; only enabled providers answer (the fake one outside production).
Route::post('couriers/{provider}', WebhookController::class)->where('provider', '[a-z0-9_]{1,32}')->middleware('throttle:600,1')->name('couriers.webhook');
