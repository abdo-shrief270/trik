<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Billing\Http\Controllers\GatewayWebhookController;

// Payment gateways' notifications (#149): `/webhooks/billing/{gateway}`, verified by each gateway's signature. Throttled
// per IP like the other payment and courier webhooks (follow-up 2026-12-22: a flood of bad signatures costs a hash each).
Route::post('billing/{gateway}', GatewayWebhookController::class)->where('gateway', 'fake|paymob|fawry|instapay')
    ->middleware('throttle:600,1')->name('webhooks.billing');
