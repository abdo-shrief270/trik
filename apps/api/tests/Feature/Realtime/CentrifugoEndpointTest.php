<?php

declare(strict_types=1);

use App\Support\Realtime\CentrifugoRealtime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Production's CENTRIFUGO_API_URL is the API (`…/api`); the code used to append `/api/batch` to it, so every publish
 * went to `/api/api/batch` (404) and real time never reached the browsers.
 */
it('builds API URLs from the server or the API base, never /api/api', function (string $url): void {
    expect(CentrifugoRealtime::endpoint($url, 'batch'))->toBe('http://centrifugo:8000/api/batch')
        ->and(CentrifugoRealtime::endpoint($url, 'info'))->toBe('http://centrifugo:8000/api/info');
})->with(['http://centrifugo:8000', 'http://centrifugo:8000/', 'http://centrifugo:8000/api', 'http://centrifugo:8000/api/']);

it('publishes to /api/batch with production\'s URL form', function (): void {
    Http::fake(['centrifugo:8000/*' => Http::response([])]);
    (new CentrifugoRealtime('http://centrifugo:8000/api', 'k'))->publish([['channel' => 'inbox:x', 'data' => ['type' => 'ping']]]);
    Http::assertSent(fn (Request $r) => $r->url() === 'http://centrifugo:8000/api/batch' && $r->header('X-API-Key') === ['k']);
});
