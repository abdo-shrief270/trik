<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Billing\Http\Controllers\GatewayWebhookController;

// Payment gateways' notifications (#149): `/webhooks/billing/{gateway}`, verified by each gateway's signature.
Route::post('billing/{gateway}', GatewayWebhookController::class)->where('gateway', 'fake|paymob|fawry|instapay')->name('webhooks.billing');
