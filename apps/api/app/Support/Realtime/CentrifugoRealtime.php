<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use Illuminate\Support\Facades\Http;
use Throwable;

/** Centrifugo's server API: one HTTP call per batch (POST /api/batch). */
final class CentrifugoRealtime implements Realtime
{
    // The Http facade, not an injected factory: this is a singleton, and under Octane (and in tests)
    // the factory behind the facade is per request.
    public function __construct(private readonly string $url, private readonly string $apiKey) {}

    public function publish(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        try {
            Http::withHeaders(['X-API-Key' => $this->apiKey])
                ->timeout(2)
                ->connectTimeout(1)
                ->post(self::endpoint($this->url, 'batch'), [
                    'commands' => array_map(fn (array $m): array => ['publish' => $m], $messages),
                ])
                ->throw();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A server API method's URL. CENTRIFUGO_API_URL may be the server (`http://centrifugo:8000`) or its API
     * (`http://centrifugo:8000/api`, as production's app.env has it): both work, never `/api/api/...`.
     */
    public static function endpoint(string $url, string $method): string
    {
        $base = (string) preg_replace('#/api$#', '', rtrim($url, '/'));

        return "{$base}/api/{$method}";
    }
}
