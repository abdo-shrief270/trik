<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The base for a consumer of contract events (from Redpanda, or handed over in process): checks the envelope, enters
 * the event's workspace and runs handle() at most once per event_id (ConsumedEvents). Subclasses name themselves
 * (consumer()), list the schemas they take (schemas()) and implement handle().
 */
abstract class OutboxConsumer
{
    abstract public function consumer(): string;

    /** @return list<string> e.g. ['order.confirmed.v1'] */
    abstract public function schemas(): array;

    /** @param array{event_id: string, schema: string, occurred_at: string, workspace_id: string, data: array<string, mixed>} $envelope */
    abstract protected function handle(array $envelope): void;

    /**
     * @param  array<string, mixed>  $envelope
     * @return bool true when handled now; false for a duplicate or a schema this consumer doesn't take
     */
    final public function consume(array $envelope): bool
    {
        foreach (['event_id', 'schema', 'occurred_at', 'workspace_id'] as $key) {
            if (! isset($envelope[$key]) || ! is_string($envelope[$key])) {
                throw new InvalidArgumentException("The event has no {$key}.");
            }
        }
        if (! Str::isUuid($envelope['event_id']) || ! Str::isUuid($envelope['workspace_id']) || ! is_array($envelope['data'] ?? null)) {
            throw new InvalidArgumentException('The event envelope is malformed.');
        }
        if (! in_array($envelope['schema'], $this->schemas(), true)) {
            return false;
        }

        /** @var array{event_id: string, schema: string, occurred_at: string, workspace_id: string, data: array<string, mixed>} $envelope */
        return app(TenantContext::class)->run($envelope['workspace_id'], fn (): bool => app(ConsumedEvents::class)->once(
            $this->consumer(), $envelope['workspace_id'], $envelope['event_id'], fn () => $this->handle($envelope),
        ));
    }
}
