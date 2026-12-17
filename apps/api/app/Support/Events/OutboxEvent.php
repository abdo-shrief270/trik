<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * An event with a contract in packages/contracts/events (#29, ADR 0006). Outbox::record() writes its envelope in the
 * transaction of the change it describes; the relay publishes it. The same object is then published in process
 * (EventPublisher) after commit, as before: listeners don't change.
 */
interface OutboxEvent
{
    /**
     * The contract envelope: event_id (UUIDv7, consumers deduplicate on it), schema (e.g. `order.confirmed.v1`),
     * occurred_at (ISO 8601), workspace_id and data.
     *
     * @return array{event_id: string, schema: string, occurred_at: string, workspace_id: string, data: array<string, mixed>}
     */
    public function toContract(): array;

    /** What the event is about (an order's id…): events of one aggregate are published in the order they were written. */
    public function aggregateId(): string;
}
