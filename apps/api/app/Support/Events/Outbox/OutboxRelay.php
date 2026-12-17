<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Publishes events_outbox rows (#29, ADR 0006). On each shard (one relay at a time per shard, a cache lock):
 *  1. the owner connection lists the oldest unpublished rows (ids and workspaces only, the partial index);
 *  2. per workspace, inside it (RLS), their envelopes are read and handed to the transport, oldest first;
 *  3. accepted rows are stamped `published_at`; a failed workspace keeps its rows (attempts + 1, last_error) and is
 *     retried next run from the same row, so one aggregate's events never go out of order. Other workspaces go on.
 * At least once: a crash between the transport and the stamp sends those rows again; consumers deduplicate.
 */
final class OutboxRelay
{
    public function __construct(
        private readonly Shards $shards,
        private readonly TenantContext $tenant,
        private readonly OutboxTransport $transport,
    ) {}

    /** @return array{published: int, failed: int, skipped_shards: int} */
    public function relayOnce(int $limit): array
    {
        $totals = ['published' => 0, 'failed' => 0, 'skipped_shards' => 0];

        $this->shards->eachOwner(function (Connection $owner, int $shard) use ($limit, &$totals): void {
            $lock = Cache::lock('outbox-relay:'.$shard, 300);
            if (! $lock->get()) {
                $totals['skipped_shards']++; // another relay is on this shard

                return;
            }

            try {
                // A workspace that fails keeps its rows at the head of the queue: when a full page held one, list again
                // without the failed workspaces, so one stuck workspace (a record the broker refuses) can't hold back
                // the rest of the shard. A few pages at most; the success path lists once.
                $failedWorkspaces = [];
                for ($page = 0; $page < 5; $page++) {
                    /** @var list<object{seq: int|string, workspace_id: string}> $rows */
                    $rows = $failedWorkspaces === []
                        ? $owner->select('select seq, workspace_id from events_outbox where published_at is null order by seq limit ?', [$limit])
                        : $owner->select('select seq, workspace_id from events_outbox where published_at is null and workspace_id <> all (?::uuid[]) order by seq limit ?', ['{'.implode(',', $failedWorkspaces).'}', $limit]);
                    $byWorkspace = [];
                    foreach ($rows as $row) {
                        $byWorkspace[(string) $row->workspace_id][] = (int) $row->seq;
                    }
                    $failedBefore = count($failedWorkspaces);
                    foreach ($byWorkspace as $workspace => $seqs) {
                        [$published, $failed] = $this->tenant->run($workspace, fn (): array => $this->relayWorkspace($workspace, $seqs));
                        $totals['published'] += $published;
                        $totals['failed'] += $failed;
                        if ($failed > 0) {
                            $failedWorkspaces[] = $workspace;
                        }
                    }
                    if (count($rows) < $limit || count($failedWorkspaces) === $failedBefore) {
                        break;
                    }
                }
            } finally {
                $lock->release();
            }
        });

        return $totals;
    }

    /**
     * @param  list<int>  $seqs
     * @return array{0: int, 1: int} published, failed
     */
    private function relayWorkspace(string $workspace, array $seqs): array
    {
        $messages = DB::table('events_outbox')->whereIn('seq', $seqs)->whereNull('published_at')->orderBy('seq')
            ->get(['seq', 'event_id', 'schema', 'aggregate_id', 'payload'])
            ->map(fn (object $r): OutboxMessage => new OutboxMessage((int) $r->seq, (string) $r->event_id, (string) $r->schema, $workspace, (string) $r->aggregate_id, (string) $r->payload))
            ->all();
        if ($messages === []) {
            return [0, 0];
        }
        $done = array_map(fn (OutboxMessage $m): int => $m->seq, $messages);

        try {
            $this->transport->publish(array_values($messages));
        } catch (Throwable $e) {
            DB::table('events_outbox')->whereIn('seq', $done)->update(['attempts' => DB::raw('attempts + 1'), 'last_error' => Str::limit($e->getMessage(), 990)]);
            Log::warning('outbox.relay_failed', ['workspace_id' => $workspace, 'count' => count($done), 'transport' => $this->transport->name(), 'error' => Str::limit($e->getMessage(), 300)]);

            return [0, count($done)];
        }

        DB::table('events_outbox')->whereIn('seq', $done)->update(['published_at' => now(), 'attempts' => DB::raw('attempts + 1'), 'last_error' => null]);

        return [count($done), 0];
    }

    /**
     * The backlog per shard, for `trik:outbox:status`, the relay's log line and alerts: unpublished rows, the oldest
     * one's age in seconds, and the most attempts any of them has had.
     *
     * @return array<int, array{pending: int, oldest_seconds: int|null, max_attempts: int}>
     */
    public function backlog(): array
    {
        return $this->shards->eachOwner(function (Connection $owner): array {
            $row = $owner->selectOne(<<<'SQL'
                select count(*) as pending, extract(epoch from now() - min(created_at))::bigint as oldest, coalesce(max(attempts), 0) as max_attempts
                from events_outbox where published_at is null
                SQL);

            return [
                'pending' => (int) ($row->pending ?? 0),
                'oldest_seconds' => isset($row->oldest) ? (int) $row->oldest : null,
                'max_attempts' => (int) ($row->max_attempts ?? 0),
            ];
        });
    }

    /**
     * Deletes published rows and consumed-event marks older than the retention, in bounded batches on each shard.
     *
     * @return array{outbox: int, consumed: int}
     */
    public function prune(int $days, int $batch = 5000): array
    {
        $cutoff = now()->subDays(max(1, $days));
        $totals = ['outbox' => 0, 'consumed' => 0];

        $this->shards->eachOwner(function (Connection $owner) use ($cutoff, $batch, &$totals): void {
            do {
                $deleted = $owner->delete('delete from events_outbox where seq in (select seq from events_outbox where published_at < ? limit ?)', [$cutoff, $batch]);
                $totals['outbox'] += $deleted;
            } while ($deleted === $batch);
            do {
                $deleted = $owner->delete('delete from events_consumed where ctid in (select ctid from events_consumed where consumed_at < ? limit ?)', [$cutoff, $batch]);
                $totals['consumed'] += $deleted;
            } while ($deleted === $batch);
        });

        return $totals;
    }
}
