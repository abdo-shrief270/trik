<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Payments\Http\Controllers\DepositController;
use Modules\Payments\Http\Controllers\FakeCheckoutController;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:deposits'])->group(function (): void {
    Route::get('orders/{order}/deposit', [DepositController::class, 'show'])->whereUuid('order')->middleware('can:orders.orders.view')->name('payments.deposit');
    Route::post('orders/{order}/deposit/received', [DepositController::class, 'received'])->whereUuid('order')->middleware('can:payments.deposits.record')->name('payments.deposit.received');
    Route::get('orders/{order}/deposit/proof', [DepositController::class, 'proof'])->whereUuid('order')->middleware('can:orders.orders.view')->name('payments.deposit.proof');
    Route::post('orders/{order}/deposit/waive', [DepositController::class, 'waive'])->whereUuid('order')->middleware('can:payments.deposits.waive')->name('payments.deposit.waive');
});

// FAKE gateway page (no sign-in; refused in production and where deposit_links is off)
Route::get('pay/fake/{token}', [FakeCheckoutController::class, 'show'])->where('token', '[A-Za-z0-9]{1,64}')->name('payments.fake');
Route::post('pay/fake/{token}', [FakeCheckoutController::class, 'complete'])->where('token', '[A-Za-z0-9]{1,64}')->name('payments.fake.complete');
