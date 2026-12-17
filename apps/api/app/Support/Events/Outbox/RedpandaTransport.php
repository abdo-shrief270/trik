<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Publishes through the Redpanda HTTP Proxy (pandaproxy, `POST /topics/{topic}`, JSON v2), so PHP needs no Kafka
 * extension. Topic: `<prefix><schema without its version>` (trik.order.confirmed). Key: the aggregate id, so one
 * order's events land on one partition in order. Delivery is at least once: a batch that half succeeded is sent again
 * whole, and consumers deduplicate on `event_id`. The proxy's own producer settings (idempotence, acks=all) apply.
 */
final class RedpandaTransport implements OutboxTransport
{
    public function name(): string
    {
        return 'redpanda';
    }

    public function publish(array $messages): void
    {
        $url = rtrim((string) config('trik.outbox.redpanda.proxy_url'), '/');
        if ($url === '') {
            throw new RuntimeException('REDPANDA_PROXY_URL is not set.');
        }

        // consecutive messages of one topic go in one request; the order between requests is kept
        /** @var list<array{topic: string, records: list<array{key: string, value: mixed}>}> $groups */
        $groups = [];
        $topic = null;
        $records = [];
        foreach ($messages as $m) {
            $next = self::topic($m->schema);
            if ($topic !== null && $next !== $topic) {
                $groups[] = ['topic' => $topic, 'records' => $records];
                $records = [];
            }
            $topic = $next;
            $records[] = ['key' => $m->aggregateId, 'value' => json_decode($m->payload, true, 512, JSON_THROW_ON_ERROR)];
        }
        if ($topic !== null) {
            $groups[] = ['topic' => $topic, 'records' => $records];
        }

        foreach ($groups as $group) {
            $request = Http::timeout(max(1, (int) config('trik.outbox.redpanda.timeout', 5)))
                ->withHeaders(['Content-Type' => 'application/vnd.kafka.json.v2+json', 'Accept' => 'application/vnd.kafka.v2+json']);
            $user = (string) config('trik.outbox.redpanda.username');
            if ($user !== '') {
                $request = $request->withBasicAuth($user, (string) config('trik.outbox.redpanda.password'));
            }

            $response = $request->withBody((string) json_encode(['records' => $group['records']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'application/vnd.kafka.json.v2+json')
                ->post($url.'/topics/'.rawurlencode($group['topic']));

            if (! $response->successful()) {
                throw new RuntimeException("Redpanda proxy answered {$response->status()} for {$group['topic']}.");
            }
            foreach ((array) $response->json('offsets', []) as $offset) {
                if (is_array($offset) && isset($offset['error_code']) && (int) $offset['error_code'] !== 0) {
                    throw new RuntimeException("Redpanda refused a record for {$group['topic']} (error {$offset['error_code']}).");
                }
            }
        }
    }

    public static function topic(string $schema): string
    {
        return (string) config('trik.outbox.redpanda.topic_prefix', 'trik.').(string) preg_replace('/\.v\d+$/', '', $schema);
    }
}
