<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Search\Http\SearchController;

// The command bar (M5), behind the `command_bar` flag. No route permission: each section follows the person's own.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:command_bar'])->group(function (): void {
    Route::get('search', SearchController::class)->name('search');
});
