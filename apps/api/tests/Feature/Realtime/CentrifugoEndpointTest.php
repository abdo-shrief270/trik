<?php

declare(strict_types=1);

use App\Support\Realtime\CentrifugoRealtime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Platform\Application\SystemHealth;

/*
 * Production's CENTRIFUGO_API_URL is the API (`…/api`); the code used to append `/api/batch` to it, so every publish
 * went to `/api/api/batch` (404) and real time never reached the browsers.
 */
it('builds API URLs from the server or the API base, never /api/api', function (string $url): void {
    expect(CentrifugoRealtime::endpoint($url, 'batch'))->toBe('http://centrifugo:8000/api/batch')
        ->and(CentrifugoRealtime::endpoint($url, 'info'))->toBe('http://centrifugo:8000/api/info');
})->with(['http://centrifugo:8000', 'http://centrifugo:8000/', 'http://centrifugo:8000/api', 'http://centrifugo:8000/api/']);

/*
 * Centrifugo decodes the `info` request into an object: `[]` (an empty PHP array as JSON) was rejected, and the health
 * check, so the public status page, showed real time as an outage while it worked.
 */
it('asks Centrifugo for its info with a JSON object body', function (): void {
    config(['services.centrifugo.url' => 'http://centrifugo:8000/api', 'services.centrifugo.api_key' => 'k']);
    Http::fake(['centrifugo:8000/*' => Http::response(['result' => ['nodes' => [['num_clients' => 3], ['num_clients' => 2]]]])]);

    expect(app(SystemHealth::class)->centrifugo())->toBe(['nodes' => 2, 'clients' => 5]);
    Http::assertSent(fn (Request $r) => $r->url() === 'http://centrifugo:8000/api/info' && $r->body() === '{}'
        && $r->header('X-API-Key') === ['k'] && $r->header('Content-Type') === ['application/json']);
});

it('publishes to /api/batch with production\'s URL form', function (): void {
    Http::fake(['centrifugo:8000/*' => Http::response([])]);
    (new CentrifugoRealtime('http://centrifugo:8000/api', 'k'))->publish([['channel' => 'inbox:x', 'data' => ['type' => 'ping']]]);
    Http::assertSent(fn (Request $r) => $r->url() === 'http://centrifugo:8000/api/batch' && $r->header('X-API-Key') === ['k']);
});
