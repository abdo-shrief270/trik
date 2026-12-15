<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Payments\Http\Controllers\WebhookController;

Route::post('payments/{gateway}', WebhookController::class)->where('gateway', '[a-z]{2,16}')->name('webhooks.payments');
