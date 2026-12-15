<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\MessageCosts\Http\Controllers\MessageCostController;

// What messages cost (#133–#136): behind the `reports` feature until the screens ship.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:reports'])->prefix('message-costs')->name('message-costs.')->group(function (): void {
    Route::get('meter', [MessageCostController::class, 'meter'])->middleware('can:analytics.reports.view')->name('meter');
    Route::get('rates', [MessageCostController::class, 'rates'])->middleware('can:analytics.reports.view')->name('rates');
    Route::get('budget', [MessageCostController::class, 'budget'])->middleware('can:analytics.reports.view')->name('budget.show');
    Route::put('budget', [MessageCostController::class, 'updateBudget'])->middleware('can:message_costs.budget.manage')->name('budget.update');
});
