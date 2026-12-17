<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

use App\Support\Events\OutboxEvent;
use App\Support\Features\Features;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes contract events to events_outbox (#29, ADR 0006) in the caller's transaction, on the workspace's shard: the
 * event commits with the change or not at all. One statement for any number of events; nothing (not even a query)
 * for workspaces without the `outbox` feature. The relay (OutboxRelay) publishes them later.
 */
final class Outbox
{
    public function record(OutboxEvent ...$events): int
    {
        if ($events === []) {
            return 0;
        }
        if (DB::transactionLevel() === 0) {
            // outside a transaction the row could commit without the change (or the change without it)
            throw new LogicException('Outbox::record() must run inside the transaction of the change.');
        }

        $rows = [];
        $enabled = [];
        foreach ($events as $event) {
            $envelope = $event->toContract();
            $workspace = $envelope['workspace_id'];
            if (! ($enabled[$workspace] ??= Features::enabled('outbox', $workspace))) {
                continue;
            }
            $rows[] = [
                'event_id' => $envelope['event_id'],
                'workspace_id' => $workspace,
                'schema' => $envelope['schema'],
                'aggregate_id' => $event->aggregateId(),
                'payload' => json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'occurred_at' => $envelope['occurred_at'],
            ];
        }

        if ($rows !== []) {
            DB::table('events_outbox')->insert($rows);
        }

        return count($rows);
    }
}
