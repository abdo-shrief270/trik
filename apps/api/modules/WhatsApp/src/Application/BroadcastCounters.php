<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Support\Facades\DB;

/**
 * Moves the counters of whatsapp_broadcast_stats (#354): how many of a broadcast's sends are in each status now.
 * Every writer of whatsapp_broadcast_sends statuses collects its moves (from → to, per broadcast) and applies them in
 * one statement, in the same transaction or right after its own statement: never one update per message.
 */
final class BroadcastCounters
{
    /** The counted statuses, in the table's column order. */
    public const array STATUSES = ['queued', 'sent', 'delivered', 'read', 'failed', 'cancelled'];

    /** @var array<string, array<string, int>> broadcast id => status => delta */
    private array $deltas = [];

    public function move(string $broadcastId, ?string $from, string $to, int $count = 1): void
    {
        if ($count === 0 || $from === $to) {
            return;
        }
        if ($from !== null && in_array($from, self::STATUSES, true)) {
            $this->deltas[$broadcastId][$from] = ($this->deltas[$broadcastId][$from] ?? 0) - $count;
        }
        if (in_array($to, self::STATUSES, true)) {
            $this->deltas[$broadcastId][$to] = ($this->deltas[$broadcastId][$to] ?? 0) + $count;
        }
    }

    public function isEmpty(): bool
    {
        return $this->deltas === [];
    }

    /**
     * Applies and forgets the collected moves: one statement whatever the number of broadcasts. A broadcast without a
     * stats row (sent before the counters existed) is skipped.
     *
     * @param  string|null  $connection  null: the active workspace's (the sweep passes a shard's owner connection)
     */
    public function flush(?string $connection = null): void
    {
        if ($this->deltas === []) {
            return;
        }

        $values = [];
        $bindings = [];
        foreach ($this->deltas as $broadcastId => $byStatus) {
            $values[] = '(?::uuid, ?::int, ?::int, ?::int, ?::int, ?::int, ?::int)';
            $bindings[] = $broadcastId;
            foreach (self::STATUSES as $status) {
                $bindings[] = $byStatus[$status] ?? 0;
            }
        }
        $this->deltas = [];

        $set = implode(', ', array_map(fn (string $s): string => "\"{$s}\" = t.\"{$s}\" + v.\"{$s}\"", self::STATUSES));
        $columns = implode(', ', array_map(fn (string $s): string => "\"{$s}\"", self::STATUSES));

        // the broadcasts are locked first, in the order of their ids: two batches with the same ones never wait for each other
        DB::connection($connection)->update(
            "with v (broadcast_id, {$columns}) as (values ".implode(', ', $values).'),'
            .' locked as materialized (select v.* from whatsapp_broadcast_stats t join v on v.broadcast_id = t.broadcast_id order by t.broadcast_id for no key update of t)'
            ." update whatsapp_broadcast_stats t set {$set}, updated_at = now() from locked v where t.broadcast_id = v.broadcast_id",
            $bindings,
        );
    }
}
