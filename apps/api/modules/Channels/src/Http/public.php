<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Channels\Http\Controllers\PublicLinkController;
use Modules\Channels\Http\Controllers\WebchatController;

// The public short links on the API domain (#139, #128): outside /v1, no session or cookies, rate limited per IP, wrong codes
// apart (a campaign's customers share their mobile network's address).
// Apart from those, too, the script of a button that is gone: every visitor of the shop's site still asks for it.
Route::middleware('throttle:channels-public')->name('channels.public.')->group(function (): void {
    Route::get('c/{code}', [PublicLinkController::class, 'chat'])->where('code', '[^/]{1,64}')->middleware('customer-link:chat-links,60')->name('chat');
    Route::get('r/{code}', [PublicLinkController::class, 'tracked'])->where('code', '[^/]{1,64}')->middleware('customer-link:chat-links,60')->name('tracked');
    Route::get('w/{key}.js', [PublicLinkController::class, 'script'])->where('key', '[^/.]{1,64}')->middleware('customer-link:button-scripts,60')->name('script');
});

// The website chat's public API (#275): outside /v1, no session or cookies, CORS for the widget's own sites only.
Route::middleware('throttle:webchat-public')->prefix('webchat/{key}')->where(['key' => '[^/]{1,64}'])->name('channels.webchat.')->group(function (): void {
    Route::options('{path}', [WebchatController::class, 'preflight'])->where('path', 'session|messages|handoff')->name('preflight');
    Route::post('session', [WebchatController::class, 'session'])->name('session');
    Route::get('messages', [WebchatController::class, 'messages'])->name('messages');
    Route::post('messages', [WebchatController::class, 'send'])->name('send');
    Route::post('handoff', [WebchatController::class, 'handoff'])->name('handoff');
});
