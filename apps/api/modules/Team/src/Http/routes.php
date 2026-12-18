<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Team\Http\Controllers\AgentController;
use Modules\Team\Http\Controllers\AssignmentController;
use Modules\Team\Http\Controllers\BranchController;
use Modules\Team\Http\Controllers\ResponseStatsController;
use Modules\Team\Http\Controllers\RulesController;
use Modules\Team\Http\Controllers\TeamController;

// Teams, agents and the inbox's rules: inbox features, behind the inbox's flag.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:inbox'])->name('team.')->group(function (): void {
    Route::prefix('team')->group(function (): void {
        Route::get('rules', [RulesController::class, 'show'])->middleware('can:workspace.teams.view')->name('rules.show');
        Route::patch('rules', [RulesController::class, 'update'])->middleware('can:workspace.teams.manage')->name('rules.update');

        Route::get('teams', [TeamController::class, 'index'])->middleware('can:workspace.teams.view')->name('teams.index');
        Route::post('teams', [TeamController::class, 'store'])->middleware('can:workspace.teams.manage')->name('teams.store');
        Route::patch('teams/{team}', [TeamController::class, 'update'])->whereUuid('team')->middleware('can:workspace.teams.manage')->name('teams.update');
        Route::delete('teams/{team}', [TeamController::class, 'destroy'])->whereUuid('team')->middleware('can:workspace.teams.manage')->name('teams.destroy');

        Route::get('agents', [AgentController::class, 'index'])->middleware('can:workspace.members.view')->name('agents.index');
        Route::get('agents/me', [AgentController::class, 'me'])->name('agents.me');
        Route::put('agents/me/status', [AgentController::class, 'status'])->middleware(['can:inbox.conversations.reply', 'throttle:30,1'])->name('agents.status');
        Route::post('agents/me/heartbeat', [AgentController::class, 'heartbeat'])->middleware(['can:inbox.conversations.reply', 'throttle:20,1'])->name('agents.heartbeat');
        Route::patch('agents/{user}', [AgentController::class, 'update'])->whereUuid('user')->middleware('can:workspace.teams.manage')->name('agents.update');

        // branches (#291): the places each one serves and its team; behind `branches` until the screens ship
        Route::middleware('feature:branches')->group(function (): void {
            Route::get('branches', [BranchController::class, 'index'])->middleware('can:workspace.branches.view')->name('branches.index');
            Route::post('branches', [BranchController::class, 'store'])->middleware('can:workspace.branches.manage')->name('branches.store');
            Route::patch('branches/{branch}', [BranchController::class, 'update'])->whereUuid('branch')->middleware('can:workspace.branches.manage')->name('branches.update');
            Route::delete('branches/{branch}', [BranchController::class, 'destroy'])->whereUuid('branch')->middleware('can:workspace.branches.manage')->name('branches.destroy');
        });

        Route::get('response-times', ResponseStatsController::class)->middleware('can:analytics.reports.view')->name('response-times');
    });

    Route::get('inbox/conversations/{conversation}/assignments', [AssignmentController::class, 'index'])
        ->whereUuid('conversation')->middleware('can:inbox.conversations.view')->name('assignments.index');
});
