<?php

declare(strict_types=1);

use App\Support\Realtime\CentrifugoRealtime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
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

/** A server of its own for one test: it writes down what it gets, and with which connection. @return array{resource, string, string} */
function centrifugoStandIn(int $status = 200): array
{
    $log = tempnam(sys_get_temp_dir(), 'centrifugo');
    $server = proc_open([PHP_BINARY, '-r', <<<'PHP'
        [$log, $status] = [$argv[1], $argv[2]];
        $server = stream_socket_server('tcp://127.0.0.1:0');
        file_put_contents($log, stream_socket_get_name($server, false)."\n");
        for ($n = 1; $c = @stream_socket_accept($server, 20); $n++) {
            while (($line = fgets($c)) !== false) {
                [$head, $length] = [$line, 0];
                while (($line = fgets($c)) !== false && $line !== "\r\n") {
                    $head .= $line;
                    $length = stripos($line, 'content-length:') === 0 ? (int) substr($line, 15) : $length;
                }
                file_put_contents($log, json_encode(['connection' => $n, 'head' => $head, 'body' => stream_get_contents($c, $length)])."\n", FILE_APPEND);
                fwrite($c, "HTTP/1.1 {$status} X\r\nContent-Type: application/json\r\nContent-Length: 2\r\n\r\n{}");
            }
        }
        PHP, $log, (string) $status], [], $pipes);
    for ($i = 0; $i < 500 && ! str_contains((string) file_get_contents($log), "\n"); $i++) {
        usleep(10_000);
    }

    return [$server, 'http://'.trim((string) file_get_contents($log)), $log];
}

/** @return list<array{connection: int, head: string, body: string}> */
function centrifugoGot(string $log): array
{
    return array_map(fn (string $line): array => json_decode($line, true), array_slice(file($log, FILE_IGNORE_NEW_LINES), 1));
}

it('publishes to /api/batch with production\'s URL form, one call after the other on one connection', function (): void {
    [$server, $url, $log] = centrifugoStandIn();
    try {
        $realtime = new CentrifugoRealtime($url.'/api', 'k');
        $realtime->publish([['channel' => 'inbox:x', 'data' => ['type' => 'ping']], ['channel' => 'user:y', 'data' => ['type' => 'pong']]]);
        $realtime->publish([]); // nothing to say: no call
        $realtime->publish([['channel' => 'inbox:x', 'data' => ['type' => 'أهلاً']]]);
        $got = centrifugoGot($log);
        expect($got)->toHaveCount(2)
            ->and($got[0]['head'])->toStartWith('POST /api/batch ')->toContain('X-API-Key: k')->toContain('Content-Type: application/json')
            ->and(json_decode($got[0]['body'], true))->toBe(['commands' => [['publish' => ['channel' => 'inbox:x', 'data' => ['type' => 'ping']]], ['publish' => ['channel' => 'inbox:x:chats', 'data' => ['type' => 'ping']]], ['publish' => ['channel' => 'user:y', 'data' => ['type' => 'pong']]]]])
            ->and(json_decode($got[1]['body'], true)['commands'][0]['publish']['data']['type'])->toBe('أهلاً')
            ->and(array_column($got, 'connection'))->toBe([1, 1]);
    } finally {
        proc_terminate($server);
        unlink($log);
    }
});

it('reports a refusal and a server that is away, and never fails the caller', function (): void {
    Exceptions::fake();
    [$server, $url, $log] = centrifugoStandIn(status: 401);
    try {
        (new CentrifugoRealtime($url, 'wrong'))->publish([['channel' => 'inbox:x', 'data' => ['type' => 'ping']]]);
        Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'HTTP 401'));
    } finally {
        proc_terminate($server);
        unlink($log);
    }
    (new CentrifugoRealtime('http://127.0.0.1:1', 'k'))->publish([['channel' => 'inbox:x', 'data' => ['type' => 'ping']]]);
    Exceptions::assertReportedCount(2);
});
