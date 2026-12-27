<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Payments\Http\Controllers\AccountController;
use Modules\Payments\Http\Controllers\DepositController;
use Modules\Payments\Http\Controllers\FakeCheckoutController;
use Modules\Payments\Http\Controllers\LinkController;
use Modules\Payments\Http\Controllers\LinkPage;
use Modules\Payments\Http\Controllers\PaymentPageController;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:deposits'])->group(function (): void {
    Route::get('orders/{order}/deposit', [DepositController::class, 'show'])->whereUuid('order')->middleware('can:orders.orders.view')->name('payments.deposit');
    Route::post('orders/{order}/deposit/received', [DepositController::class, 'received'])->whereUuid('order')->middleware('can:payments.deposits.record')->name('payments.deposit.received');
    Route::get('orders/{order}/deposit/proof', [DepositController::class, 'proof'])->whereUuid('order')->middleware('can:orders.orders.view')->name('payments.deposit.proof');
    Route::post('orders/{order}/deposit/waive', [DepositController::class, 'waive'])->whereUuid('order')->middleware('can:payments.deposits.waive')->name('payments.deposit.waive');
});

// FAKE gateway page (no sign-in; refused in production and where deposit_links is off)
Route::get('pay/fake/{token}', [FakeCheckoutController::class, 'show'])->where('token', '[A-Za-z0-9]{1,64}')->name('payments.fake');
Route::post('pay/fake/{token}', [FakeCheckoutController::class, 'complete'])->where('token', '[A-Za-z0-9]{1,64}')->name('payments.fake.complete');

// WP20 (#205, #215, #189): the seller's gateway accounts and payment links, behind the `payment_links` flag
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:payment_links'])->group(function (): void {
    Route::get('payments/accounts', [AccountController::class, 'index'])->middleware('can:payments.accounts.view')->name('payments.accounts');
    Route::post('payments/accounts', [AccountController::class, 'store'])->middleware(['can:payments.accounts.manage', 'idempotency:required'])->name('payments.accounts.store');
    Route::patch('payments/accounts/{account}', [AccountController::class, 'update'])->whereUuid('account')->middleware('can:payments.accounts.manage')->name('payments.accounts.update');
    Route::delete('payments/accounts/{account}', [AccountController::class, 'destroy'])->whereUuid('account')->middleware('can:payments.accounts.manage')->name('payments.accounts.destroy');
    Route::get('payments/settings', [LinkController::class, 'settings'])->middleware('can:payments.accounts.view')->name('payments.settings');
    Route::put('payments/settings', [LinkController::class, 'updateSettings'])->middleware('can:payments.accounts.manage')->name('payments.settings.update');
    Route::get('orders/{order}/payment-links', [LinkController::class, 'index'])->whereUuid('order')->middleware('can:orders.orders.view')->name('payments.links');
    Route::post('orders/{order}/payment-links', [LinkController::class, 'store'])->whereUuid('order')->middleware(['can:payments.links.create', 'idempotency:required'])->name('payments.links.store');
    Route::post('payment-links/{link}/send', [LinkController::class, 'send'])->whereUuid('link')->middleware('can:payments.links.create')->name('payments.links.send');
    Route::post('payment-links/{link}/cancel', [LinkController::class, 'cancel'])->whereUuid('link')->middleware('can:payments.links.create')->name('payments.links.cancel');
    Route::post('payment-links/{link}/refund', [LinkController::class, 'refund'])->whereUuid('link')->middleware(['can:payments.links.refund', 'idempotency:required'])->name('payments.links.refund');
});

// FAKE gateway account's payment page (no sign-in; never in production)
Route::get('pay/link/{token}', [LinkPage::class, 'show'])->where('token', '[A-Za-z0-9]{1,64}')->name('payments.link.page');
Route::post('pay/link/{token}', [LinkPage::class, 'complete'])->where('token', '[A-Za-z0-9]{1,64}')->name('payments.link.complete');

// The customer's payment page data (A14, C2, C3): the link's secret token instead of a session; nothing personal
Route::get('pay/{token}', [PaymentPageController::class, 'show'])->where('token', '[A-Za-z0-9]{40}')
    ->withoutMiddleware('throttle:api')->middleware(['throttle:customer-pages', 'customer-link:pay,300,60'])->name('payments.page');
