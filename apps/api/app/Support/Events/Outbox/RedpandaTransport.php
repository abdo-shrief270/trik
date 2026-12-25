<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

/**
 * Publishes through the Redpanda HTTP Proxy (RedpandaProxy). Topic: `<prefix><schema without its version>` (trik.order.confirmed). Key: the aggregate id, so one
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
            RedpandaProxy::produce($group['topic'], $group['records']);
        }
    }

    public static function topic(string $schema): string
    {
        return RedpandaProxy::topic((string) preg_replace('/\.v\d+$/', '', $schema));
    }
}
