<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Automations\Http\Controllers\AutomationController;

// Automations (WP21): behind the `automations` feature until it is released. Owners, admins and marketers manage;
// supervisors and read-only members view.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:automations'])->prefix('automations')->name('automations.')->group(function (): void {
    Route::get('/', [AutomationController::class, 'index'])->middleware('can:automations.automations.view')->name('index');
    Route::post('/', [AutomationController::class, 'store'])->middleware('can:automations.automations.manage')->name('store');
    Route::get('summary', [AutomationController::class, 'summary'])->middleware('can:automations.automations.view')->name('summary');
    Route::get('recipes', [AutomationController::class, 'recipes'])->middleware('can:automations.automations.view')->name('recipes');
    Route::post('recipes/{key}/install', [AutomationController::class, 'install'])->where('key', '[a-z0-9_]{1,64}')
        ->middleware('can:automations.automations.manage')->name('recipes.install');

    Route::prefix('{automation}')->whereUuid('automation')->group(function (): void {
        Route::get('/', [AutomationController::class, 'show'])->middleware('can:automations.automations.view')->name('show');
        Route::patch('/', [AutomationController::class, 'update'])->middleware('can:automations.automations.manage')->name('update');
        Route::delete('/', [AutomationController::class, 'destroy'])->middleware('can:automations.automations.manage')->name('destroy');
        Route::post('publish', [AutomationController::class, 'publish'])->middleware('can:automations.automations.manage')->name('publish');
        Route::post('pause', [AutomationController::class, 'pause'])->middleware('can:automations.automations.manage')->name('pause');
        Route::post('resume', [AutomationController::class, 'resume'])->middleware('can:automations.automations.manage')->name('resume');
        Route::get('versions', [AutomationController::class, 'versions'])->middleware('can:automations.automations.view')->name('versions');
        Route::post('versions/{version}/restore', [AutomationController::class, 'restore'])->whereNumber('version')
            ->middleware('can:automations.automations.manage')->name('versions.restore');
        Route::post('test', [AutomationController::class, 'test'])->middleware('can:automations.automations.manage')->name('test');
        Route::get('runs', [AutomationController::class, 'runs'])->middleware('can:automations.automations.view')->name('runs');
        Route::get('runs/{run}', [AutomationController::class, 'run'])->whereUuid('run')->middleware('can:automations.automations.view')->name('runs.show');
        Route::get('stats', [AutomationController::class, 'stats'])->middleware('can:automations.automations.view')->name('stats');
    });
});
