<?php

declare(strict_types=1);

use App\Support\Http\ResponseLimit;
use App\Support\Http\ResponseTooLarge;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/*
 * The response size cap (#564 review), against a real HTTP server on 127.0.0.1 (PHP's built-in server) and the real
 * cURL handler: the fakes don't stream, so only a real transfer shows the cut.
 */

const LIMIT_ROUTER = <<<'PHP'
    <?php
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path === '/small') { echo 'ok'; return; }
    if ($path === '/headers') { header('Content-Type: application/json'); echo json_encode(['accept_encoding' => $_SERVER['HTTP_ACCEPT_ENCODING'] ?? null]); return; }
    if ($path === '/declared') { header('Content-Length: '.(10 * 1024 * 1024)); echo str_repeat('d', 64 * 1024); return; }
    if ($path === '/endless') {
        http_response_code(201);
        for ($i = 0; $i < 400; $i++) { echo str_repeat('e', 32 * 1024); flush(); usleep(10000); }
        return;
    }
    if ($path === '/bomb') { header('Content-Encoding: gzip'); echo gzencode(str_repeat("\0", 20 * 1024 * 1024), 9); return; }
    http_response_code(404);
    PHP;

beforeEach(function (): void {
    Http::allowStrayRequests();
    $dir = sys_get_temp_dir().'/trik-limit-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/router.php', LIMIT_ROUTER);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);
    $this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $dir.'/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $this->base = "http://127.0.0.1:{$port}";
    $this->dir = $dir;
    for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
        usleep(100_000);
    }
});

afterEach(function (): void {
    proc_terminate($this->server);
    proc_close($this->server);
    @unlink($this->dir.'/router.php');
    @rmdir($this->dir);
});

function limited(ResponseLimit $limit, string $url): Response
{
    return $limit->send(Http::timeout(20), fn (PendingRequest $h): Response => $h->get($url));
}

it('passes answers under the cap, asking for them uncompressed', function (): void {
    expect(limited(new ResponseLimit(1024), $this->base.'/small')->body())->toBe('ok')
        ->and(limited(new ResponseLimit(1024), $this->base.'/headers')->json('accept_encoding'))->toBe('identity');
});

it('stops a transfer whose declared length is over the cap', function (): void {
    $limit = ResponseLimit::megabytes(1);
    expect(fn () => limited($limit, $this->base.'/declared'))->toThrow(ResponseTooLarge::class, 'larger than 1 MB')
        ->and($limit->status())->toBe(200);
});

it('stops an endless answer once it passes the cap, keeping the status it saw', function (): void {
    $limit = ResponseLimit::megabytes(1);
    $memory = memory_get_usage();
    memory_reset_peak_usage();
    $started = hrtime(true);
    expect(fn () => limited($limit, $this->base.'/endless'))->toThrow(ResponseTooLarge::class)
        ->and($limit->exceeded())->toBeTrue()
        ->and($limit->status())->toBe(201)
        // 12.5 MB were on offer, 10 ms apart per 32 KB: the cut came after about 1 MB, never read whole
        ->and(memory_get_peak_usage() - $memory)->toBeLessThan(4 * 1024 * 1024)
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.5);
});

it('never unpacks a compressed answer: a gzip bomb stays small bytes', function (): void {
    $response = limited(ResponseLimit::megabytes(1), $this->base.'/bomb');
    expect(strlen($response->body()))->toBeLessThan(1024 * 1024);
});
