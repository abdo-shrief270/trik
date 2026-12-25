<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Writes records through the Redpanda HTTP Proxy (pandaproxy, `POST /topics/{topic}`, JSON v2), so PHP needs no Kafka
 * extension. Returns once every record is stored (the proxy's producer: idempotent, acks=all); anything else throws, and
 * then some of the records may be there all the same. An exception never holds a record's content. Stateless (Octane).
 */
final class RedpandaProxy
{
    public static function configured(): bool
    {
        return (string) config('trik.outbox.redpanda.proxy_url') !== '';
    }

    /** `<prefix><name>` (trik.order.confirmed). */
    public static function topic(string $name): string
    {
        return (string) config('trik.outbox.redpanda.topic_prefix', 'trik.').$name;
    }

    /** @param list<array{key: string, value: mixed}> $records */
    public static function produce(string $topic, array $records): void
    {
        $url = rtrim((string) config('trik.outbox.redpanda.proxy_url'), '/');
        if ($url === '') {
            throw new RuntimeException('REDPANDA_PROXY_URL is not set.');
        }

        $request = Http::timeout(max(1, (int) config('trik.outbox.redpanda.timeout', 5)))
            ->withHeaders(['Content-Type' => 'application/vnd.kafka.json.v2+json', 'Accept' => 'application/vnd.kafka.v2+json']);
        $user = (string) config('trik.outbox.redpanda.username');
        if ($user !== '') {
            $request = $request->withBasicAuth($user, (string) config('trik.outbox.redpanda.password'));
        }

        $response = $request->withBody((string) json_encode(['records' => $records], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'application/vnd.kafka.json.v2+json')
            ->post($url.'/topics/'.rawurlencode($topic));

        if (! $response->successful()) {
            throw new RuntimeException("Redpanda proxy answered {$response->status()} for {$topic}.");
        }
        foreach ((array) $response->json('offsets', []) as $offset) {
            if (is_array($offset) && isset($offset['error_code']) && (int) $offset['error_code'] !== 0) {
                throw new RuntimeException("Redpanda refused a record for {$topic} (error {$offset['error_code']}).");
            }
        }
    }
}
