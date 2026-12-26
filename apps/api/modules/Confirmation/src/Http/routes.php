<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Confirmation\Http\Controllers\AddressRequestController;
use Modules\Confirmation\Http\Controllers\BulkController;
use Modules\Confirmation\Http\Controllers\CallController;
use Modules\Confirmation\Http\Controllers\ConfirmationController;
use Modules\Confirmation\Http\Controllers\PowerupController;
use Modules\Confirmation\Http\Controllers\SetupController;
use Modules\Confirmation\Http\Controllers\SummaryController;

// what the shop still has to do (the home page): every member, before their email is confirmed too
Route::middleware(['auth:sanctum', 'workspace'])->get('workspace/setup', SetupController::class)->name('workspace.setup');

Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:orders'])->group(function (): void {
    Route::get('confirmation/settings', [ConfirmationController::class, 'settings'])->middleware('can:confirmation.settings.view')->name('confirmation.settings');
    Route::put('confirmation/settings', [ConfirmationController::class, 'updateSettings'])->middleware('can:confirmation.settings.manage')->name('confirmation.settings.update');
    Route::get('confirmation/summary', SummaryController::class)->middleware('can:orders.orders.view')->name('confirmation.summary');
    Route::post('confirmation/bulk', [BulkController::class, 'store'])->middleware(['can:orders.orders.confirm', 'idempotency:required'])->name('confirmation.bulk');
    Route::get('orders/{order}/address-request', [AddressRequestController::class, 'show'])->whereUuid('order')->middleware('can:orders.orders.view')->name('orders.address-request');
    Route::post('orders/{order}/address-request', [AddressRequestController::class, 'store'])->whereUuid('order')->middleware(['can:orders.orders.update', 'idempotency:required'])->name('orders.address-request.store');
    Route::get('orders/{order}/confirmation', [ConfirmationController::class, 'forOrder'])->whereUuid('order')->middleware('can:orders.orders.view')->name('orders.confirmation');
    // the ladder (#194) and holds (#190, #198)
    Route::get('orders/{order}/attempts', [PowerupController::class, 'attempts'])->whereUuid('order')->middleware('can:orders.orders.view')->name('orders.attempts');
    Route::post('orders/{order}/hold/release', [PowerupController::class, 'releaseHold'])->whereUuid('order')->middleware('can:confirmation.holds.release')->name('orders.hold.release');
});

// an agent asks for a deposit (#191); seeing, receiving and waiving it are the Payments module's
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:deposits'])->group(function (): void {
    Route::post('orders/{order}/deposit', [PowerupController::class, 'requestDeposit'])->whereUuid('order')->middleware(['can:payments.deposits.record', 'idempotency:required'])->name('orders.deposit.request');
});

// the call queue (#193)
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:call_queue'])->group(function (): void {
    Route::get('calls', [CallController::class, 'index'])->middleware('can:confirmation.calls.work')->name('calls.index');
    Route::post('calls/next', [CallController::class, 'next'])->middleware('can:confirmation.calls.work')->name('calls.next');
    Route::post('calls/{call}/claim', [CallController::class, 'claim'])->whereUuid('call')->middleware('can:confirmation.calls.work')->name('calls.claim');
    Route::post('calls/{call}/release', [CallController::class, 'release'])->whereUuid('call')->middleware('can:confirmation.calls.work')->name('calls.release');
    Route::post('calls/{call}/dial', [CallController::class, 'dial'])->whereUuid('call')->middleware('can:confirmation.calls.work')->name('calls.dial');
    Route::post('calls/{call}/outcome', [CallController::class, 'outcome'])->whereUuid('call')->middleware('can:confirmation.calls.work')->name('calls.outcome');
});
