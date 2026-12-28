<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Team\Http\Controllers\AgentController;
use Modules\Team\Http\Controllers\AssignmentController;
use Modules\Team\Http\Controllers\BranchController;
use Modules\Team\Http\Controllers\ResponseStatsController;
use Modules\Team\Http\Controllers\RulesController;
use Modules\Team\Http\Controllers\SupervisionController;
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
        Route::put('agents/me/status', [AgentController::class, 'status'])->middleware(['can:inbox.conversations.reply', 'throttle:30,1,agent-status'])->name('agents.status');
        Route::post('agents/me/heartbeat', [AgentController::class, 'heartbeat'])->middleware(['can:inbox.conversations.reply', 'throttle:20,1,agent-heartbeat'])->name('agents.heartbeat');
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

// Supervision (WP27, the `supervision` feature): the live view, take-over and coaching (#277), quality scorecards (#278),
// targets and commission (#279), activity (#280). `team/me/*`: each agent's own.
Route::middleware(['auth:sanctum', 'verified.email', 'workspace', 'feature:inbox', 'feature:supervision'])->prefix('team')->name('team.')->group(function (): void {
    Route::get('supervision/live', [SupervisionController::class, 'live'])->middleware('can:team.supervision.view')->name('supervision.live');
    Route::post('supervision/conversations/{conversation}/take-over', [SupervisionController::class, 'takeOver'])->whereUuid('conversation')->middleware('can:team.supervision.manage')->name('supervision.take-over');
    Route::post('supervision/conversations/{conversation}/reassign', [SupervisionController::class, 'reassign'])->whereUuid('conversation')->middleware('can:team.supervision.manage')->name('supervision.reassign');
    Route::get('supervision/agents/{user}/notes', [SupervisionController::class, 'notes'])->whereUuid('user')->middleware('can:team.supervision.manage')->name('coaching.index');
    Route::post('supervision/agents/{user}/notes', [SupervisionController::class, 'addNote'])->whereUuid('user')->middleware(['can:team.supervision.manage', 'idempotency:required'])->name('coaching.store');
    Route::delete('supervision/notes/{note}', [SupervisionController::class, 'deleteNote'])->whereUuid('note')->middleware('can:team.supervision.manage')->name('coaching.destroy');
    Route::get('activity', [SupervisionController::class, 'activity'])->middleware('can:team.supervision.view')->name('activity.index');

    Route::get('quality/checklists', [SupervisionController::class, 'checklists'])->middleware('can:team.quality.view')->name('quality.checklists.index');
    Route::post('quality/checklists', [SupervisionController::class, 'storeChecklist'])->middleware('can:team.quality.manage')->name('quality.checklists.store');
    Route::put('quality/checklists/{checklist}', [SupervisionController::class, 'updateChecklist'])->whereUuid('checklist')->middleware('can:team.quality.manage')->name('quality.checklists.update');
    Route::get('quality/reviews', [SupervisionController::class, 'reviews'])->middleware('can:team.quality.view')->name('quality.reviews.index');
    Route::post('quality/reviews', [SupervisionController::class, 'storeReview'])->middleware(['can:team.quality.review', 'idempotency:required'])->name('quality.reviews.store');
    Route::get('quality/scores', [SupervisionController::class, 'scores'])->middleware('can:team.quality.view')->name('quality.scores');

    Route::get('targets', [SupervisionController::class, 'targets'])->middleware('can:team.targets.view')->name('targets.index');
    Route::put('targets/{user}/{month}', [SupervisionController::class, 'setTarget'])->whereUuid('user')->where('month', '[0-9]{4}-[0-9]{2}')->middleware('can:team.targets.manage')->name('targets.update');

    Route::get('me/coaching-notes', [SupervisionController::class, 'myNotes'])->middleware('can:inbox.conversations.reply')->name('me.coaching');
    Route::get('me/quality-reviews', [SupervisionController::class, 'myReviews'])->middleware('can:inbox.conversations.reply')->name('me.quality');
    Route::get('me/targets', [SupervisionController::class, 'myTargets'])->middleware('can:inbox.conversations.reply')->name('me.targets');
    Route::get('me/activity', [SupervisionController::class, 'myActivity'])->middleware('can:inbox.conversations.reply')->name('me.activity');
});
