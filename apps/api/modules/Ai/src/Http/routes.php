<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Ai\Http\Controllers\AgentController;
use Modules\Ai\Http\Controllers\AssistController;
use Modules\Ai\Http\Controllers\KnowledgeController;

// WP22. The assistant (inbox composer, voice note transcripts, template advice) behind `ai_assist`; the agent behind
// `ai_agent`. Settings and usage answer when either is on (checked in the controller).
Route::middleware(['auth:sanctum', 'verified.email', 'workspace'])->prefix('ai')->name('ai.')->group(function (): void {
    Route::get('settings', [AgentController::class, 'settings'])->middleware('can:ai.settings.view')->name('settings.show');
    Route::put('settings', [AgentController::class, 'updateSettings'])->middleware('can:ai.settings.manage')->name('settings.update');
    Route::get('usage', [AgentController::class, 'usage'])->middleware('can:ai.settings.view')->name('usage');

    Route::middleware('feature:ai_assist')->prefix('assist')->name('assist.')->group(function (): void {
        Route::post('conversations/{conversation}/suggestion', [AssistController::class, 'suggestion'])->middleware('can:ai.assist.use')->name('suggestion');
        Route::post('conversations/{conversation}/summary', [AssistController::class, 'summary'])->middleware('can:ai.assist.use')->name('summary');
        Route::post('compose', [AssistController::class, 'compose'])->middleware('can:ai.assist.use')->name('compose');
        Route::get('messages/{message}/transcript', [AssistController::class, 'showTranscript'])->middleware('can:inbox.conversations.view')->name('transcript.show');
        Route::post('messages/{message}/transcript', [AssistController::class, 'transcribe'])->middleware('can:ai.assist.use')->name('transcript.create');
        Route::post('template-category', [AssistController::class, 'templateCategory'])->middleware('can:whatsapp.templates.view')->name('template-category');
    });

    Route::middleware('feature:ai_agent')->group(function (): void {
        Route::get('knowledge', [KnowledgeController::class, 'index'])->middleware('can:ai.settings.view')->name('knowledge.index');
        Route::post('knowledge', [KnowledgeController::class, 'store'])->middleware(['can:ai.settings.manage', 'idempotency:required'])->name('knowledge.store');
        Route::post('knowledge/search', [KnowledgeController::class, 'search'])->middleware('can:ai.settings.view')->name('knowledge.search');
        Route::post('knowledge/{source}/refresh', [KnowledgeController::class, 'refresh'])->middleware('can:ai.settings.manage')->name('knowledge.refresh');
        Route::delete('knowledge/{source}', [KnowledgeController::class, 'destroy'])->middleware('can:ai.settings.manage')->name('knowledge.destroy');

        Route::get('answers', [AgentController::class, 'answers'])->middleware('can:ai.settings.view')->name('answers.index');
        Route::post('answers/{answer}/review', [AgentController::class, 'review'])->middleware('can:ai.answers.review')->name('answers.review');
        Route::get('actions', [AgentController::class, 'actions'])->middleware('can:ai.settings.view')->name('actions.index');
        Route::get('results', [AgentController::class, 'results'])->middleware('can:ai.settings.view')->name('results');

        Route::get('conversations/{conversation}', [AgentController::class, 'conversation'])->middleware('can:inbox.conversations.view')->name('conversations.show');
        Route::post('conversations/{conversation}/pause', [AgentController::class, 'pause'])->middleware('can:inbox.conversations.reply')->name('conversations.pause');
        Route::post('conversations/{conversation}/resume', [AgentController::class, 'resume'])->middleware('can:inbox.conversations.reply')->name('conversations.resume');
    });
});
