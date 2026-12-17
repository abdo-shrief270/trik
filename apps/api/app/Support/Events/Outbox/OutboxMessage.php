<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

/** One outbox row on its way out: the envelope as stored (JSON), and its routing. */
final readonly class OutboxMessage
{
    public function __construct(
        public int $seq,
        public string $eventId,
        public string $schema,
        public string $workspaceId,
        public string $aggregateId,
        public string $payload,
    ) {}
}
