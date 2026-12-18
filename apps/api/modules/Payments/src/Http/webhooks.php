<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Payments\Http\Controllers\GatewayWebhookController;
use Modules\Payments\Http\Controllers\WebhookController;

// a gateway's webhook to one seller account (#205), checked with that account's own secret
Route::post('payments/{gateway}/{account}', GatewayWebhookController::class)->where('gateway', '[a-z]{2,16}')->whereUuid('account')
    ->middleware('throttle:600,1')->name('webhooks.payments.account');
Route::post('payments/{gateway}', WebhookController::class)->where('gateway', '[a-z]{2,16}')->name('webhooks.payments');
