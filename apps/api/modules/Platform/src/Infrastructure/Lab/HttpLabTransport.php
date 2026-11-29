<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Lab;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Modules\Platform\Application\Lab\LabTransport;

/**
 * Real HTTP to the intake (ADR 0014 §3): by default the public API URL, so a run crosses Cloudflare and the edge like
 * a provider's delivery; `LAB_TARGET` points it elsewhere (e.g. http://api:8080 inside the server).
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
}
