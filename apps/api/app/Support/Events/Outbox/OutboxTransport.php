<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

/**
 * Where the relay sends outbox messages (trik.outbox.transport): `log`, `null` or `redpanda`. publish() returns only
 * when every message was accepted, in order; any failure throws (the relay retries the same messages next run).
 */
interface OutboxTransport
{
    public function name(): string;

    /** @param list<OutboxMessage> $messages one workspace's messages, oldest first */
    public function publish(array $messages): void;
}
