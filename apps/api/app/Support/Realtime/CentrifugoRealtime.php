<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Centrifugo's server API: one HTTP call per batch (POST /api/batch). */
final class CentrifugoRealtime implements Realtime
{
    /** While Centrifugo doesn't answer, requests and jobs don't each wait for it: it is tried again after this. */
    private const int REST_SECONDS = 5;

    private const int COMMANDS_PER_CALL = 500;

    /** hrtime, seconds. Of the process, whatever workspace or request (under Octane each request has an instance of its own) */
    private static float $restsUntil = 0.0;

    // The Http facade, not an injected factory: this is a singleton, and under Octane (and in tests)
    // the factory behind the facade is per request.
    public function __construct(private readonly string $url, private readonly string $apiKey) {}

    public function publish(array $messages): void
    {
        $this->send(array_map(fn (array $m): array => ['publish' => $m], LiveChannels::withCopies($messages)));
    }

    public function leave(string $userId, array $channels): void
    {
        $this->send(array_map(fn (string $channel): array => ['unsubscribe' => ['user' => $userId, 'channel' => $channel]], $channels));
    }

    /** @param list<array<string, array<string, mixed>>> $commands */
    private function send(array $commands): void
    {
        if ($commands === [] || hrtime(true) / 1e9 < self::$restsUntil) {
            return;
        }

        try {
            foreach (array_chunk($commands, self::COMMANDS_PER_CALL) as $some) {
                Http::withHeaders(['X-API-Key' => $this->apiKey])
                    ->timeout(2)
                    ->connectTimeout(1)
                    ->post(self::endpoint($this->url, 'batch'), ['commands' => $some])
                    ->throw();
            }
        } catch (Throwable $e) {
            if ($e instanceof ConnectionException) {
                self::$restsUntil = hrtime(true) / 1e9 + self::REST_SECONDS;
            }
            report($e);
        }
    }

    /** Tries again at once (tests: one that let it fail must not silence the next). */
    public static function awake(): void
    {
        self::$restsUntil = 0.0;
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
