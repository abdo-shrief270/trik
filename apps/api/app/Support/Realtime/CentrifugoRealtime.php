<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use CurlHandle;
use RuntimeException;
use Throwable;

/**
 * Centrifugo's server API: one HTTP call per batch (POST /api/batch). Every batch of customers' messages ends in one, so it is a plain curl
 * handle that keeps its connection: Laravel's client opened a new one each time, and took a quarter of the drain's CPU.
 */
final class CentrifugoRealtime implements Realtime
{
    /** While Centrifugo doesn't answer, requests and jobs don't each wait for it: it is tried again after this. */
    private const int REST_SECONDS = 5;

    private const int COMMANDS_PER_CALL = 500;

    /** hrtime, seconds. Of the process, whatever workspace or request (under Octane each request has an instance of its own) */
    private static float $restsUntil = 0.0;

    private ?CurlHandle $curl = null;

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
                $this->post(json_encode(['commands' => $some], JSON_THROW_ON_ERROR));
            }
        } catch (Throwable $e) {
            $this->curl = null; // the next one starts anew
            report($e);
        }
    }

    private function post(string $json): void
    {
        if ($this->curl === null) {
            $this->curl = curl_init();
            curl_setopt_array($this->curl, [
                CURLOPT_URL => self::endpoint($this->url, 'batch'),
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-API-Key: '.$this->apiKey, 'Expect:'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 1000,
                CURLOPT_TIMEOUT_MS => 2000,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_PROTOCOLS_STR => 'http,https',
            ]);
        }
        curl_setopt($this->curl, CURLOPT_POSTFIELDS, $json);
        $answer = curl_exec($this->curl);
        $status = curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        if ($answer === false) { // nobody there, or no answer in time. One that refuses is there
            self::$restsUntil = hrtime(true) / 1e9 + self::REST_SECONDS;
        }
        if ($answer === false || $status >= 400) {
            throw new RuntimeException('Centrifugo did not take the live updates: '.($answer === false ? curl_error($this->curl) : 'HTTP '.$status)); // not its answer: that may quote them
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
     *
     * @return non-empty-string
     */
    public static function endpoint(string $url, string $method): string
    {
        $base = (string) preg_replace('#/api$#', '', rtrim($url, '/'));

        return "{$base}/api/{$method}";
    }
}
