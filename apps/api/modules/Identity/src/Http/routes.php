<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Identity\Http\Controllers\AccountController;
use Modules\Identity\Http\Controllers\AuthController;
use Modules\Identity\Http\Controllers\EmailVerificationController;
use Modules\Identity\Http\Controllers\PasswordResetController;
use Modules\Identity\Http\Controllers\SessionController;
use Modules\Identity\Http\Controllers\TwoFactorController;

Route::prefix('auth')->name('identity.')->group(function (): void {
    Route::middleware('throttle:auth')->group(function (): void {
        Route::post('register', [AuthController::class, 'register'])->middleware('bot-check:register')->name('register');
        Route::post('login', [AuthController::class, 'login'])->name('login');
        Route::post('forgot-password', [PasswordResetController::class, 'sendLink'])->middleware('bot-check:forgot_password')->name('password.email');
        Route::post('reset-password', [PasswordResetController::class, 'reset'])->name('password.reset');
        // the second step of signing in (two-step sign-in): no session yet, so here with the other sign-in routes
        Route::post('two-factor/challenge', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
        // the new email's link (S1): may be opened on a device that isn't signed in
        Route::post('email/confirm', [AccountController::class, 'confirmEmailChange'])->name('email.confirm');
    });

    Route::get('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::patch('me', [AuthController::class, 'update'])->middleware('throttle:30,1')->name('me.update');
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::post('email/verification-notification', [EmailVerificationController::class, 'resend'])
            ->middleware('throttle:6,1')
            ->name('verification.send');
        Route::prefix('two-factor')->name('two-factor.')->middleware('throttle:10,1')->group(function (): void {
            Route::post('setup', [TwoFactorController::class, 'setup'])->name('setup');
            Route::post('confirm', [TwoFactorController::class, 'confirm'])->name('confirm');
            Route::post('recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('recovery-codes');
            Route::delete('/', [TwoFactorController::class, 'disable'])->name('disable');
        });
        // your own account (S1, S2). Named buckets: without a prefix every `throttle:n,m` route of a person counts together,
        // and marking notifications read would use up the password change. An email change writes to an address the
        // person types, so it has an hourly limit of its own.
        Route::post('email/change', [AccountController::class, 'requestEmailChange'])->middleware('throttle:10,60,email-change')->name('email.change');
        Route::middleware('throttle:10,1,account')->group(function (): void {
            Route::post('password', [AccountController::class, 'password'])->name('password.change');
            Route::delete('email/change', [AccountController::class, 'cancelEmailChange'])->name('email.change.cancel');
            Route::post('sessions/sign-out-others', [AccountController::class, 'signOutOthers'])->name('sessions.others');
        });
        Route::get('sessions', [SessionController::class, 'index'])->name('sessions.index');
        Route::delete('sessions/{type}/{id}', [SessionController::class, 'destroy'])
            ->whereIn('type', ['token', 'browser'])
            ->name('sessions.destroy');
    });
});
