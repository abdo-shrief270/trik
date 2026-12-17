<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

use Illuminate\Support\Facades\DB;

/**
 * Consumers are idempotent on `event_id` (ADR 0006): once() runs the handler only the first time a consumer sees an
 * event, in one transaction with the mark, so a crash leaves neither (the redelivery runs it again) and a redelivery
 * after success does nothing. Runs inside the event's workspace (the mark is a tenant row, on its shard).
 */
final class ConsumedEvents
{
    /**
     * @param  callable(): void  $handler
     * @return bool true when the handler ran, false for an event this consumer already handled
     */
    public function once(string $consumer, string $workspaceId, string $eventId, callable $handler): bool
    {
        return DB::transaction(function () use ($consumer, $workspaceId, $eventId, $handler): bool {
            $marked = DB::select(
                'insert into events_consumed (consumer, event_id, workspace_id) values (?, ?::uuid, ?::uuid) on conflict do nothing returning event_id',
                [$consumer, $eventId, $workspaceId],
            );
            if ($marked === []) {
                return false;
            }
            $handler();

            return true;
        });
    }
}
