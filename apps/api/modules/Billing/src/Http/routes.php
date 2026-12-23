<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Billing\Http\Controllers\AdminBillingController;
use Modules\Billing\Http\Controllers\BillingController;
use Modules\Billing\Http\Controllers\OrganizationBillingController;

// The plan catalogue (#147, #148): public, the same for everyone (the landing page and the app read it).
Route::get('billing/plans', [BillingController::class, 'plans'])->middleware('throttle:billing-plans')->name('billing.plans');

// The seller's billing, behind the `billing` feature until it is released.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:billing'])->prefix('billing')->name('billing.')->group(function (): void {
    Route::get('subscription', [BillingController::class, 'subscription'])->middleware('can:billing.subscription.view')->name('subscription.show');
    Route::post('subscription', [BillingController::class, 'choose'])->middleware(['can:billing.subscription.manage', 'idempotency:required'])->name('subscription.choose');
    Route::post('subscription/cancel', [BillingController::class, 'cancel'])->middleware('can:billing.subscription.manage')->name('subscription.cancel');
    Route::post('subscription/resume', [BillingController::class, 'resume'])->middleware('can:billing.subscription.manage')->name('subscription.resume');
    Route::get('usage', [BillingController::class, 'usage'])->middleware('can:billing.subscription.view')->name('usage');
    Route::get('offer', [BillingController::class, 'offer'])->middleware('can:billing.subscription.view')->name('offer');
    Route::put('overage', [BillingController::class, 'overage'])->middleware('can:billing.subscription.manage')->name('overage.update');

    Route::get('invoices', [BillingController::class, 'invoices'])->middleware('can:billing.subscription.view')->name('invoices.index');
    Route::prefix('invoices/{invoice}')->whereUuid('invoice')->name('invoices.')->group(function (): void {
        Route::get('/', [BillingController::class, 'invoice'])->middleware('can:billing.subscription.view')->name('show');
        Route::get('html', [BillingController::class, 'invoiceHtml'])->middleware('can:billing.subscription.view')->name('html');
        Route::post('pay', [BillingController::class, 'pay'])->middleware(['can:billing.subscription.manage', 'idempotency:required'])->name('pay');
    });

    Route::get('payment-methods', [BillingController::class, 'paymentMethods'])->middleware('can:billing.subscription.view')->name('payment-methods.index');
    Route::delete('payment-methods/{method}', [BillingController::class, 'removePaymentMethod'])->middleware('can:billing.subscription.manage')->whereUuid('method')->name('payment-methods.destroy');
    // where the payer lands after a checkout (?payment=<id>): whether it was really paid
    Route::get('payments/{payment}', [BillingController::class, 'payment'])->middleware('can:billing.subscription.view')->whereUuid('payment')->name('payments.show');
    Route::post('payments/{payment}/fake-complete', [BillingController::class, 'fakeComplete'])->middleware('can:billing.subscription.manage')->whereUuid('payment')->name('payments.fake-complete');

    Route::get('exports', [BillingController::class, 'exports'])->middleware('can:billing.exports.create')->name('exports.index');
    Route::post('exports', [BillingController::class, 'requestExport'])->middleware(['can:billing.exports.create', 'idempotency:required'])->name('exports.store');
    Route::get('exports/{export}/download', [BillingController::class, 'download'])->middleware('can:billing.exports.create')->whereUuid('export')->name('exports.download');
});

// The organization's billing page and contact (#371).
Route::middleware(['auth:sanctum', 'organization', 'can:organization.billing.manage'])->prefix('organization/billing')->name('organizations.billing.')->group(function (): void {
    Route::get('/', [OrganizationBillingController::class, 'show'])->name('show');
    Route::get('invoices', [OrganizationBillingController::class, 'invoices'])->name('invoices');
    Route::get('invoices/{invoice}/html', [OrganizationBillingController::class, 'invoiceHtml'])->whereUuid('invoice')->name('invoices.html');
    Route::get('contact', [OrganizationBillingController::class, 'contact'])->name('contact.show');
    Route::put('contact', [OrganizationBillingController::class, 'updateContact'])->name('contact.update');
});

// Trik HQ.
Route::prefix('admin')->middleware(['platform', 'platform.audit'])->name('platform.billing.')->group(function (): void {
    Route::get('workspaces/{workspace}/billing', [AdminBillingController::class, 'show'])->middleware('can:platform.workspaces.view')->name('show');
    Route::post('workspaces/{workspace}/billing/trial', [AdminBillingController::class, 'extendTrial'])->middleware(['can:platform.billing.manage', 'platform.step-up'])->name('trial');
    Route::post('workspaces/{workspace}/billing/credits', [AdminBillingController::class, 'credit'])->middleware(['can:platform.billing.manage', 'platform.step-up'])->name('credits');
    // the billing currency's override (#147, owner staff): from the next term
    Route::put('workspaces/{workspace}/billing/currency', [AdminBillingController::class, 'currency'])->middleware(['can:platform.billing.currency', 'platform.step-up'])->name('currency');
    Route::post('workspaces/{workspace}/billing/coupon', [AdminBillingController::class, 'coupon'])->middleware(['can:platform.billing.manage', 'platform.step-up'])->name('coupon');
    // the plan catalogue (owner staff): a change applies to new subscriptions and renewals
    Route::get('billing/plans', [AdminBillingController::class, 'plans'])->middleware('can:platform.plans.manage')->name('plans.index');
    Route::patch('billing/plans/{plan}', [AdminBillingController::class, 'updatePlan'])->middleware(['can:platform.plans.manage', 'platform.step-up'])->where('plan', '[a-z][a-z0-9_-]{1,31}')->name('plans.update');
    Route::get('billing/coupons', [AdminBillingController::class, 'coupons'])->middleware('can:platform.billing.manage')->name('coupons.index');
    Route::get('billing/coupons/uses', [AdminBillingController::class, 'couponUses'])->middleware('can:platform.billing.manage')->name('coupons.uses');
    Route::post('billing/coupons', [AdminBillingController::class, 'createCoupon'])->middleware(['can:platform.billing.manage', 'platform.step-up'])->name('coupons.store');
    Route::post('billing/coupons/{coupon}/deactivate', [AdminBillingController::class, 'deactivateCoupon'])->middleware(['can:platform.billing.manage', 'platform.step-up'])->whereUuid('coupon')->name('coupons.deactivate');
});
