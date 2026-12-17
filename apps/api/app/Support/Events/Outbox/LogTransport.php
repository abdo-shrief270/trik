<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

use Illuminate\Support\Facades\Log;

/**
 * The default while Redpanda isn't deployed: one log line per batch with the schemas and event ids (never the data:
 * it can hold customer details). The rows are stamped as published, so the backlog shows real relay health.
 */
final class LogTransport implements OutboxTransport
{
    public function name(): string
    {
        return 'log';
    }

    public function publish(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        $schemas = [];
        foreach ($messages as $m) {
            $schemas[$m->schema] = ($schemas[$m->schema] ?? 0) + 1;
        }

        Log::info('outbox.relayed', [
            'workspace_id' => $messages[0]->workspaceId,
            'count' => count($messages),
            'schemas' => $schemas,
            'event_ids' => array_map(fn (OutboxMessage $m): string => $m->eventId, array_slice($messages, 0, 50)),
        ]);
    }
}
