<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Sending;

use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\BroadcastCounters;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use RuntimeException;
use Throwable;

/**
 * A campaign's sends in the database, many in one statement. begin() takes them and counts the attempt before their requests go
 * out, finish() writes what became of them with the campaign's counters. A send that was begun and has no outcome is in doubt: its
 * worker died, the customer may have the message, and it is never sent again. In the active workspace.
 *
 * An outcome names the attempt it is of, so a late one never touches a newer attempt (as whatsapp_dispatch_finish).
 *
 * @phpstan-type Send object{id: string, created_at: string, contact_phone: string, attempts: int, error: string|null, lease: string}
 * @phpstan-type Outcome array{send: Send, result: 'sent'|'failed'|'retry', message_id?: string, error?: array<string, mixed>, wait?: int}
 */
final class BroadcastSends
{
    use DetectsConcurrencyErrors;
    use DetectsLostConnections;

    /** A begun send is its worker's for this long: more than the longest call and the writing down take. */
    public const int LEASE_SECONDS = 120;

    /** More than all drains, and the Go dispatcher when it was switched off, can have begun at a time. */
    private const int OLDEST = 2000;

    /** Seconds between tries while PostgreSQL is away. */
    private const array PATIENCE = [0.2, 0.5, 1.0, 2.0, 3.0, 3.0];

    private bool $patient = false;

    /**
     * The campaign's next sends, oldest first, begun: they are this worker's, and count as attempted from now on. Never one that
     * somebody holds, that waits for its next try, or that is in doubt; nothing for a disconnected number.
     *
     * @return list<Send> `error`: the one it had before, which release() puts back
     */
    public function begin(string $broadcastId, string $numberId, int $count): array
    {
        /** @var list<Send> $rows */
        $rows = DB::select(
            'with free as (select id, created_at from whatsapp_broadcast_sends'
            ." where broadcast_id = ? and status = 'queued' and (lease_until is null or lease_until < now()) and not (attempts > 0 and error is null)"
            ." and exists (select 1 from whatsapp_numbers where id = ? and status = 'active')"
            .' order by id limit ? for update skip locked)'
            .' update whatsapp_broadcast_sends s set attempts = s.attempts + 1, error = null, lease_until = clock_timestamp() + make_interval(secs => ?) from free'
            ." where s.id = free.id and s.created_at = free.created_at returning s.id, s.created_at, s.contact_phone, s.attempts, old.error, to_json(s.lease_until) #>> '{}' as lease",
            [$broadcastId, $numberId, $count, self::LEASE_SECONDS],
        );
        usort($rows, fn (object $a, object $b): int => strcmp((string) $a->id, (string) $b->id));

        return $rows;
    }

    /**
     * Hands back what was begun and never went out: free for the next run, and no attempt. A cancelled one stays cancelled. Only while it has the very
     * lease begin() gave it: said twice (PostgreSQL went away before it answered) it would free what another worker began meanwhile, whose attempt has
     * the same number, and the customer would be sent the message twice.
     *
     * @param  list<Send>  $sends
     */
    public function release(array $sends): void
    {
        if ($sends === []) {
            return;
        }
        $rows = array_map(fn (object $s): array => ['id' => $s->id, 'at' => $s->created_at, 'attempt' => $s->attempts, 'lease' => $s->lease, 'error' => $s->error === null ? null : json_decode($s->error)], $sends);
        [$from, $to] = self::range($sends);

        $this->patiently(fn (): int => DB::update(
            'update whatsapp_broadcast_sends s set attempts = s.attempts - 1, error = o.error, lease_until = null'
            .' from jsonb_to_recordset(?::jsonb) as o (id uuid, at timestamptz, attempt integer, lease timestamptz, error jsonb)'
            ." where s.id = o.id and s.created_at = o.at and s.created_at between ? and ? and s.status = 'queued' and s.attempts = o.attempt and s.lease_until = o.lease",
            [json_encode($rows, JSON_THROW_ON_ERROR), $from, $to],
        ));
    }

    /**
     * Writes outcomes down, with the counters, in one transaction. `sent` and `failed` count after a cancel too: it can't undo a message that was on
     * its way. `sent` also corrects a send that was given up as unknown meanwhile. `retry` waits `wait` seconds.
     *
     * Only this process knows them, and WhatsApp's id for the receipts: while the database is away it tries for ten seconds.
     *
     * @param  list<Outcome>  $outcomes
     */
    public function finish(string $broadcastId, array $outcomes): void
    {
        foreach (array_chunk($outcomes, 500) as $some) {
            try {
                $this->patiently(fn () => $this->write($broadcastId, $some));
            } catch (Throwable $e) {
                if ($this->isAway($e)) {
                    throw $e;
                }
                if (count($some) === 1) {
                    report($e); // a value PostgreSQL doesn't take: this one stays in doubt, the others don't

                    continue;
                }
                foreach ($some as $one) {
                    $this->finish($broadcastId, [$one]);
                }
            }
        }
    }

    /**
     * Does it, and again for ten seconds while PostgreSQL is away or starts. For what may be done twice, and is known here only. One
     * inside another doesn't wait longer.
     *
     * @param  Closure(): mixed  $do
     */
    public function patiently(Closure $do): void
    {
        if ($this->patient) {
            $do();

            return;
        }
        $this->patient = true;
        try {
            foreach ([...self::PATIENCE, null] as $pause) {
                try {
                    $do();

                    return;
                } catch (Throwable $e) {
                    if ($pause === null || ! $this->isAway($e)) {
                        throw $e;
                    }
                    Sleep::for((int) ($pause * 1000))->milliseconds();
                }
            }
        } finally {
            $this->patient = false;
        }
    }

    /** Laravel doesn't know what PostgreSQL says while it starts after a crash: "the database system is starting up" (57P03). */
    private function isAway(Throwable $e): bool
    {
        return $this->causedByLostConnection($e) || $this->causedByConcurrencyError($e) || Str::contains($e->getMessage(), ['SQLSTATE[08', 'SQLSTATE[57P', 'the database system is']);
    }

    /**
     * Gives up the sends in doubt whose worker's time is over: failed, with a code that says why. One that waits for its next try has its error set;
     * one not yet tried has no attempts. Looked for among the oldest only, where a begun send always is: every run asks, and a
     * campaign may have 100,000 waiting.
     */
    public function failInDoubt(string $broadcastId): void
    {
        BroadcastCounters::moving($broadcastId, 'queued', 'failed', fn (): int => DB::update(
            "with oldest as (select id, created_at from whatsapp_broadcast_sends where broadcast_id = ? and status = 'queued' order by id limit ?)"
            ." update whatsapp_broadcast_sends s set status = 'failed', failed_at = now(), lease_until = null, updated_at = now(), error = ?::jsonb from oldest o"
            ." where s.id = o.id and s.created_at = o.created_at and s.status = 'queued' and s.attempts > 0 and s.error is null and s.lease_until < now()",
            [$broadcastId, self::OLDEST, json_encode(DrainBroadcast::IN_DOUBT)],
        ));
    }

    /**
     * When nothing is free any more: whole seconds after which the first of those that somebody holds is, or that waits for its next
     * try. Null: nothing is queued.
     */
    public function nextIn(string $broadcastId): ?int
    {
        $seconds = DB::scalar(
            "select ceil(extract(epoch from min(lease_until) - now())) + 1 from (select lease_until from whatsapp_broadcast_sends where broadcast_id = ? and status = 'queued' order by id limit ?) s where lease_until > now()",
            [$broadcastId, self::OLDEST],
        );

        return is_numeric($seconds) ? (int) $seconds : null;
    }

    /** @param list<Outcome> $outcomes */
    private function write(string $broadcastId, array $outcomes): void
    {
        $rows = array_map(fn (array $o): array => [
            'id' => $o['send']->id, 'at' => $o['send']->created_at, 'attempt' => $o['send']->attempts, 'result' => $o['result'],
            'message_id' => $o['message_id'] ?? null, 'error' => $o['error'] ?? null, 'wait' => $o['wait'] ?? null,
        ], $outcomes);
        // the provider's words may not be text at all: jsonb takes neither NUL nor broken UTF-8
        array_walk_recursive($rows, fn (mixed &$v): mixed => is_string($v) ? $v = str_replace("\0", '', $v) : null);
        $json = json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        [$from, $to] = self::range(array_column($outcomes, 'send'));

        BroadcastCounters::together(function (BroadcastCounters $counters) use ($broadcastId, $json, $from, $to, $outcomes): void {
            $moves = DB::select(
                'with o as materialized (select * from jsonb_to_recordset(?::jsonb) as x (id uuid, at timestamptz, attempt integer, result text, message_id text, error jsonb, wait integer)),'
                .' hit as (select s.id, s.created_at, s.status as was, o.result, o.message_id, o.error, o.wait from o join whatsapp_broadcast_sends s on s.id = o.id and s.created_at = o.at'
                ." where s.created_at between ? and ? and s.attempts = o.attempt and (s.status = 'queued' or (s.status = 'cancelled' and o.result <> 'retry')"
                ." or (s.status = 'failed' and o.result = 'sent' and s.error ->> 'code' = 'send-outcome-unknown')) order by s.id for update of s),"
                .' done as (update whatsapp_broadcast_sends s set'
                ." status = case when hit.result = 'retry' then s.status else hit.result end,"
                ." provider_message_id = case when hit.result = 'sent' then hit.message_id else s.provider_message_id end,"
                ." sent_at = case when hit.result = 'sent' then now() else s.sent_at end,"
                ." failed_at = case hit.result when 'failed' then now() when 'sent' then null else s.failed_at end,"
                ." error = hit.error, lease_until = case when hit.result = 'retry' then now() + make_interval(secs => hit.wait) end, updated_at = now()"
                .' from hit where s.id = hit.id and s.created_at = hit.created_at returning hit.was, s.status as became)'
                .' select was, became, count(*) as n from done group by was, became',
                [$json, $from, $to],
            );
            foreach ($moves as $m) {
                $counters->move($broadcastId, (string) $m->was, (string) $m->became, (int) $m->n);
            }
            if (array_sum(array_column($moves, 'n')) < count($outcomes)) {
                $this->look($broadcastId, $json, $from, $to, count($outcomes));
            }
        });
    }

    /**
     * An outcome that changed nothing is usual: the campaign was cancelled, or it was written before. One whose send isn't there at all is not: row-level
     * security hides it from a session without its workspace, or it was deleted meanwhile. Said, because nothing else would.
     */
    private function look(string $broadcastId, string $json, string $from, string $to, int $outcomes): void
    {
        $there = DB::scalar('select count(*) from jsonb_to_recordset(?::jsonb) as o (id uuid, at timestamptz) join whatsapp_broadcast_sends s on s.id = o.id and s.created_at = o.at where s.created_at between ? and ?', [$json, $from, $to]);
        if (is_numeric($there) && (int) $there < $outcomes) {
            report(new RuntimeException(($outcomes - (int) $there)." outcomes of campaign {$broadcastId} found no send to write them to."));
        }
    }

    /**
     * The table is partitioned by month on created_at: with the range only the partitions these live in are touched.
     *
     * @param  list<Send>  $sends
     * @return array{string, string}
     */
    private static function range(array $sends): array
    {
        $times = array_map(fn (object $s): string => (string) $s->created_at, $sends);

        sort($times);

        return [(string) array_first($times), (string) array_last($times)];
    }
}
