<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Support\Facades\DB;

/**
 * Puts a broadcast's counters right when they say that sends are queued and none is (whatsapp:sweep finds those). Until
 * v1.11.0 a worker that was killed took the counters of its last 30 seconds with it: too many `queued`, too few `sent`, and a
 * campaign that never completed. The counters move with the sends now (BroadcastCounters::together()); this is for what
 * was wrong before, and for whatever else may ever move one without the other.
 *
 * No race with sends or receipts: every writer changes its sends first and then takes the counters' row, both in one
 * transaction. While this holds that row nobody can commit either; what is committed is in the count, and what isn't
 * adds itself afterwards. In the active workspace (row-level security).
 */
final class RecountBroadcast
{
    /** Broadcasts to look at: $connection's (a shard's owner). One probe of the index on queued sends for each that says it has some. */
    public const string WRONG = <<<'SQL'
        select t.broadcast_id, t.workspace_id from whatsapp_broadcast_stats t
        where t.queued <> 0 and t.updated_at < now() - make_interval(secs => ?)
          and not exists (select 1 from whatsapp_broadcast_sends s where s.broadcast_id = t.broadcast_id and s.status = 'queued' and s.created_at >= t.created_at - interval '1 minute')
        order by t.updated_at limit ?
        SQL;

    /** @return bool false: nothing to put right, or somebody is writing right now (the next sweep looks again) */
    public function handle(string $broadcastId): bool
    {
        return DB::transaction(function () use ($broadcastId): bool {
            $stats = DB::selectOne('select created_at, queued, queued + sent + delivered + "read" + failed + cancelled as total from whatsapp_broadcast_stats where broadcast_id = ? for update skip locked', [$broadcastId]);
            if ($stats === null || (int) $stats->queued === 0) {
                return false;
            }
            // a statement of its own, so it sees everything committed before the row above was locked
            $counts = [];
            foreach (DB::select("select status, count(*) as n from whatsapp_broadcast_sends where broadcast_id = ? and created_at >= ?::timestamptz - interval '1 minute' group by status", [$broadcastId, $stats->created_at]) as $row) {
                $counts[(string) $row->status] = (int) $row->n;
            }
            if (($counts['queued'] ?? 0) > 0) {
                return false;
            }

            if (array_sum($counts) !== (int) $stats->total) {
                // some sends are gone (a customer erased, the retention): what became of them is only in the counters. The lost
                // moves were sends that went out
                $counters = new BroadcastCounters;
                $counters->move($broadcastId, 'queued', 'sent', (int) $stats->queued);
                $counters->flush();

                return true;
            }

            DB::update(
                'update whatsapp_broadcast_stats set '.implode(', ', array_map(fn (string $s): string => "\"{$s}\" = ?", BroadcastCounters::STATUSES)).', updated_at = now() where broadcast_id = ?',
                [...array_map(fn (string $s): int => $counts[$s] ?? 0, BroadcastCounters::STATUSES), $broadcastId],
            );

            return true;
        });
    }
}
