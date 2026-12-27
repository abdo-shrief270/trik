<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Database\Kept;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Moves the counters of whatsapp_broadcast_stats (#354): how many of a broadcast's sends are in each status now.
 * Every writer of whatsapp_broadcast_sends statuses collects its moves (from → to, per broadcast) and applies them in
 * one statement, **in the transaction of its own write** (together()): held in memory until later they are lost with the
 * worker, and the broadcast's numbers stay wrong and its campaign never ends. It locks the sends first, then the counters.
 * RecountBroadcast relies on both.
 */
final class BroadcastCounters
{
    /** The counted statuses, in the table's column order. */
    public const array STATUSES = ['queued', 'sent', 'delivered', 'read', 'failed', 'cancelled'];

    /** @var array<string, array<string, int>> broadcast id => status => delta */
    private array $deltas = [];

    /**
     * Runs a write and moves the counters it collects, in one transaction. Again after a deadlock (the sweep and a deletion
     * lock in their own order).
     *
     * @template T
     *
     * @param  Closure(self): T  $write
     * @return T
     */
    public static function together(Closure $write): mixed
    {
        return DB::transaction(function () use ($write): mixed {
            $counters = new self;
            $result = $write($counters);
            $counters->flush();

            return $result;
        }, attempts: 3);
    }

    /**
     * As together(), for a write that moves all its sends of one broadcast the same way.
     *
     * @param  Closure(): int  $write  returns how many
     */
    public static function moving(string $broadcastId, string $from, string $to, Closure $write): int
    {
        return self::together(function (self $counters) use ($broadcastId, $from, $to, $write): int {
            $count = $write();
            $counters->move($broadcastId, $from, $to, $count);

            return $count;
        });
    }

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

        ksort($this->deltas);
        $bindings = [Kept::array(array_map('strval', array_keys($this->deltas)))];
        foreach (self::STATUSES as $status) {
            $bindings[] = Kept::array(array_map(fn (array $byStatus): string => (string) ($byStatus[$status] ?? 0), $this->deltas));
        }
        $this->deltas = [];

        $set = implode(', ', array_map(fn (string $s): string => "\"{$s}\" = t.\"{$s}\" + v.\"{$s}\"", self::STATUSES));
        $columns = implode(', ', array_map(fn (string $s): string => "\"{$s}\"", self::STATUSES));

        // the broadcasts are locked first, in the order of their ids: two batches with the same ones never wait for each other. A plan for each
        // workspace: one made in a shop with a single campaign read all campaigns of the biggest shop, for each batch of receipts
        Kept::affectFor(
            $connection === null ? (string) app(TenantContext::class)->id() : '',
            'with v as (select * from unnest(?::uuid[]'.str_repeat(', ?::int[]', count(self::STATUSES)).") as v (broadcast_id, {$columns})),"
            .' locked as materialized (select v.* from whatsapp_broadcast_stats t join v on v.broadcast_id = t.broadcast_id order by t.broadcast_id for no key update of t)'
            ." update whatsapp_broadcast_stats t set {$set}, updated_at = now() from locked v where t.broadcast_id = v.broadcast_id",
            $bindings,
            DB::connection($connection),
        );
    }
}
