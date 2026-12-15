<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Channels\Http\Controllers\PublicLinkController;

// The public short links on the API domain (#139, #128): outside /v1, no session or cookies, rate limited per IP.
Route::middleware('throttle:channels-public')->name('channels.public.')->group(function (): void {
    Route::get('c/{code}', [PublicLinkController::class, 'chat'])->where('code', '[^/]{1,64}')->name('chat');
    Route::get('r/{code}', [PublicLinkController::class, 'tracked'])->where('code', '[^/]{1,64}')->name('tracked');
    Route::get('w/{key}.js', [PublicLinkController::class, 'script'])->where('key', '[^/.]{1,64}')->name('script');
});
