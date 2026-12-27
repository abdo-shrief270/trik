<?php

declare(strict_types=1);

use App\Support\Realtime\CentrifugoRealtime;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

/*
 * What Centrifugo is really sent, whichever client sends it: read at the other end of a socket, so that another way to send
 * (a kept connection) has to do all of it as well.
 */
beforeEach(function (): void {
    Http::allowStrayRequests();
    $this->log = tempnam(sys_get_temp_dir(), 'live');
    $this->server = proc_open([PHP_BINARY, '-r', <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        file_put_contents($argv[1], stream_socket_get_name($server, false)."\n");
        while ($c = @stream_socket_accept($server, 30)) {
            while (($line = fgets($c)) !== false) {
                $length = 0;
                while (($line = fgets($c)) !== false && $line !== "\r\n") {
                    $length = stripos($line, 'content-length:') === 0 ? (int) substr($line, 15) : $length;
                }
                file_put_contents($argv[1], str_replace("\n", ' ', stream_get_contents($c, $length))."\n", FILE_APPEND);
                fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
                break;
            }
            fclose($c);
        }
        PHP, $this->log], [], $pipes);
    for ($i = 0; $i < 500 && ! str_contains((string) file_get_contents($this->log), "\n"); $i++) {
        usleep(10_000);
    }
    $this->url = 'http://'.trim((string) file_get_contents($this->log)).'/api';
    $this->got = fn (): array => array_map(fn (string $line): array => json_decode($line, true)['commands'], array_slice((array) file($this->log, FILE_IGNORE_NEW_LINES), 1));
});
afterEach(function (): void {
    proc_terminate($this->server);
    unlink($this->log);
});

it('sends each event of the inbox to those who see only its half, too', function (): void {
    (new CentrifugoRealtime($this->url, 'k'))->publish([['channel' => 'inbox:w1', 'data' => ['type' => 'order.updated']], ['channel' => 'user:u1', 'data' => ['type' => 'badges.updated']]]);
    expect(array_map(fn (array $c): string => $c['publish']['channel'].' '.$c['publish']['data']['type'], ($this->got)()[0]))
        ->toBe(['inbox:w1 order.updated', 'orders:w1 order.updated', 'user:u1 badges.updated']);
});

it('takes a person off the channels they may no longer hear', function (): void {
    (new CentrifugoRealtime($this->url, 'k'))->leave('u1', ['inbox:w1', 'workspace:w1:orders']);
    (new CentrifugoRealtime($this->url, 'k'))->leave('u1', []);
    expect(($this->got)())->toBe([[['unsubscribe' => ['user' => 'u1', 'channel' => 'inbox:w1']], ['unsubscribe' => ['user' => 'u1', 'channel' => 'workspace:w1:orders']]]]);
});

it('rests after a Centrifugo that did not answer, whichever instance asks next', function (): void {
    Exceptions::fake();
    $ping = [['channel' => 'user:u1', 'data' => ['type' => 'ping']]];
    (new CentrifugoRealtime('http://127.0.0.1:1', 'k'))->publish($ping);
    Exceptions::assertReportedCount(1);
    (new CentrifugoRealtime($this->url, 'k'))->publish($ping); // under Octane each request has an instance of its own
    expect(($this->got)())->toBe([]);
    CentrifugoRealtime::awake();
    (new CentrifugoRealtime($this->url, 'k'))->publish($ping);
    expect(($this->got)())->toHaveCount(1);
});
