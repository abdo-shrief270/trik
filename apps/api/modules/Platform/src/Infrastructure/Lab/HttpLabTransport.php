<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Lab;

use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Modules\Platform\Application\Lab\LabTransport;

/**
 * Real HTTP to the intake (ADR 0014 §3): by default the public API URL, so a run crosses Cloudflare and the edge like
 * a provider's delivery; `LAB_TARGET` points it elsewhere (e.g. http://api:8080 inside the server). Load runs use
 * `LAB_LOAD_TARGET` (default: the same), so Cloudflare's rate limits don't become what's measured.
 */
final class HttpLabTransport implements LabTransport
{
    public function send(string $method, string $path, array $headers, string $body): array
    {
        $base = rtrim((string) (config('trik.lab.target') ?: config('app.url')), '/');
        $started = hrtime(true);

        try {
            $response = Http::withHeaders(['User-Agent' => 'Trik-System-Lab/1', ...$headers])
                ->withBody($body, $headers['Content-Type'] ?? 'application/json')
                ->timeout((int) config('trik.lab.timeout', 10))
                ->send($method, $base.$path);
        } catch (ConnectionException $e) {
            return ['status' => 0, 'body' => ['error' => 'unreachable: '.mb_substr($e->getMessage(), 0, 300)], 'ms' => (int) ((hrtime(true) - $started) / 1_000_000)];
        }

        return ['status' => $response->status(), 'body' => $response->json() ?? mb_substr($response->body(), 0, 2000), 'ms' => (int) ((hrtime(true) - $started) / 1_000_000)];
    }

    public function sendMany(array $requests, int $concurrency): array
    {
        $base = rtrim((string) (config('trik.lab.load.target') ?: config('trik.lab.target') ?: config('app.url')), '/');
        /** @var array<int, float> $times */
        $times = [];

        $responses = Http::pool(function (Pool $pool) use ($requests, $base, &$times): array {
            $out = [];
            foreach ($requests as $i => $r) {
                $out[] = $pool->as((string) $i)
                    ->withHeaders(['User-Agent' => 'Trik-System-Lab/1 (load)', ...$r['headers']])
                    ->withBody($r['body'], $r['headers']['Content-Type'] ?? 'application/json')
                    ->timeout((int) config('trik.lab.timeout', 10))
                    ->withOptions(['on_stats' => function (TransferStats $stats) use ($i, &$times): void {
                        $times[$i] = $stats->getTransferTime() * 1000;
                    }])
                    ->post($base.$r['path']);
            }

            return $out;
        }, max(1, $concurrency));

        $results = [];
        foreach (array_keys($requests) as $i) {
            $r = $responses[(string) $i] ?? null;
            // anything that isn't a response (refused, timed out) counts as status 0
            $results[] = ['status' => $r instanceof Response ? $r->status() : 0, 'ms' => round($times[$i] ?? 0.0, 2)];
        }

        return $results;
    }
}
