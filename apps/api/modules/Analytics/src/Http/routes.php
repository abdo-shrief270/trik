<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Analytics\Http\Controllers\ConfirmationReportController;
use Modules\Analytics\Http\Controllers\DigestController;
use Modules\Analytics\Http\Controllers\OrganizationReportController;
use Modules\Analytics\Http\Controllers\PilotController;
use Modules\Analytics\Http\Controllers\ProfitReportController;
use Modules\Analytics\Http\Controllers\ReportsController;
use Modules\Analytics\Http\Controllers\ScheduleController;
use Modules\Analytics\Http\PublicApi\PublicReportsController;

Route::middleware(['auth:sanctum', 'verified.email', 'workspace'])->prefix('analytics')->name('analytics.')->group(function (): void {
    Route::get('confirmation', [ConfirmationReportController::class, 'show'])->middleware(['can:analytics.reports.view', 'feature:orders'])->name('confirmation.show');
    Route::get('pilot', [PilotController::class, 'show'])->middleware('can:analytics.reports.view')->name('pilot.show');
    Route::put('pilot', [PilotController::class, 'update'])->middleware('can:analytics.reports.manage')->name('pilot.update');
    Route::get('pilot/weekly.csv', [PilotController::class, 'weekly'])->middleware(['can:analytics.reports.view', 'throttle:20,1'])->name('pilot.weekly');

    // Reports (#140–#145), exports and schedules (#227), the digest (#226): behind `reports` until the screens ship.
    Route::middleware('feature:reports')->group(function (): void {
        Route::get('dashboard', [ReportsController::class, 'dashboard'])->middleware('can:analytics.reports.view')->name('dashboard');
        Route::get('funnel', [ReportsController::class, 'funnel'])->middleware('can:analytics.reports.view')->name('funnel');
        Route::get('agents', [ReportsController::class, 'agents'])->middleware('can:analytics.performance.view')->name('agents');
        Route::get('campaigns', [ReportsController::class, 'campaigns'])->middleware('can:analytics.reports.view')->name('campaigns');
        Route::get('campaigns/{campaign}/results', [ReportsController::class, 'campaign'])->whereUuid('campaign')->middleware('can:analytics.reports.view')->name('campaigns.results');
        Route::get('costs', [ReportsController::class, 'costs'])->middleware('can:analytics.reports.view')->name('costs');
        Route::get('exports/{report}', [ReportsController::class, 'export'])->middleware('can:analytics.reports.view')->name('exports');
        Route::get('digest', [DigestController::class, 'show'])->middleware('can:analytics.reports.view')->name('digest.show');
        Route::put('digest', [DigestController::class, 'update'])->middleware('can:analytics.reports.view')->name('digest.update');
        Route::get('schedules', [ScheduleController::class, 'index'])->middleware('can:analytics.reports.manage')->name('schedules.index');
        Route::post('schedules', [ScheduleController::class, 'store'])->middleware('can:analytics.reports.manage')->name('schedules.store');
        Route::patch('schedules/{schedule}', [ScheduleController::class, 'update'])->whereUuid('schedule')->middleware('can:analytics.reports.manage')->name('schedules.update');
        Route::delete('schedules/{schedule}', [ScheduleController::class, 'destroy'])->whereUuid('schedule')->middleware('can:analytics.reports.manage')->name('schedules.destroy');
    });

    // True profit (#223) and results per ad (#224): finance data, owners and admins only (Profit module).
    Route::get('profit', [ProfitReportController::class, 'profit'])->middleware(['feature:profit', 'can:profit.finance.read'])->name('profit');
    Route::get('ads', [ProfitReportController::class, 'ads'])->middleware(['feature:profit', 'feature:ad_spend', 'can:profit.finance.read'])->name('ads');
});

// The digest email's unsubscribe (#226): no sign-in, a signature over the path and query instead.
Route::post('analytics/digest/unsubscribe', [DigestController::class, 'unsubscribe'])->middleware(['signed:relative', 'throttle:10,1'])->name('analytics.digest.unsubscribe');

// The organization report across brands (#372): the workspaces of the organization the viewer belongs to and may see
// reports in, read-only.
Route::middleware(['auth:sanctum', 'organization', 'can:organization.reports.view'])->prefix('organization/reports')->name('analytics.organization.')->group(function (): void {
    Route::get('brands', [OrganizationReportController::class, 'brands'])->name('brands');
    Route::get('brands.csv', [OrganizationReportController::class, 'csv'])->name('brands.csv');
});

// The public API (#284): a developer key with the scope (Developer module, `api-key`), not a member session; the
// key's own limits replace the app-wide per-IP one.
Route::prefix('public')->name('public.')->withoutMiddleware('throttle:api')->group(function (): void {
    Route::get('reports/dashboard', [PublicReportsController::class, 'dashboard'])->middleware(['api-key:reports:read', 'feature:reports'])->name('reports.dashboard');
    Route::get('reports/funnel', [PublicReportsController::class, 'funnel'])->middleware(['api-key:reports:read', 'feature:reports'])->name('reports.funnel');
});
