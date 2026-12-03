<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Support\Http\Controllers\DeskController;
use Modules\Support\Http\Controllers\SellerTicketsController;

/*
 * The help desk (plan 2 in docs/plan/hq, D1–D2).
 *
 * Sellers: /v1/support/tickets, their own requests only (any signed-in user; the app sends its workspace when it has one).
 * Staff: /v1/admin/desk, behind `platform` like every admin route (anyone who isn't staff gets 404).
 */
Route::middleware('auth:sanctum')->prefix('support/tickets')->name('support.tickets.')->group(function (): void {
    Route::get('/', [SellerTicketsController::class, 'index'])->name('index');
    Route::post('/', [SellerTicketsController::class, 'store'])->middleware(['throttle:support-requests', 'idempotency:required'])->name('store');
    Route::get('{ticket}', [SellerTicketsController::class, 'show'])->name('show');
    Route::post('{ticket}/messages', [SellerTicketsController::class, 'reply'])->middleware(['throttle:support-requests', 'idempotency:required'])->name('reply');
});

Route::prefix('admin/desk')->middleware(['platform', 'platform.audit'])->name('desk.')->group(function (): void {
    Route::get('tickets', [DeskController::class, 'index'])->middleware('can:platform.desk.view')->name('tickets.index');
    Route::get('tickets/{ticket}', [DeskController::class, 'show'])->middleware('can:platform.desk.view')->name('tickets.show');
    Route::post('tickets/{ticket}/messages', [DeskController::class, 'post'])->middleware('can:platform.desk.reply')->name('tickets.messages');
    Route::patch('tickets/{ticket}', [DeskController::class, 'update'])->middleware('can:platform.desk.reply')->name('tickets.update');
    Route::get('agents', [DeskController::class, 'agents'])->middleware('can:platform.desk.view')->name('agents');
});
