<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Http\Problem;
use App\Support\Observability\Redactor;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\QueueTenancy;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\Cursor;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use stdClass;

/**
 * Failed queue jobs (#425): list, retry, forget. A job is known by its `uuid` (what `queue:retry` takes); `id` only
 * orders the list. A row shows what failed and why, never the job's serialized data (it can hold message text, phone
 * numbers or tokens): the job class, its queue, its workspace, and the exception's first line with digit runs and
 * emails masked.
 */
final class FailedJobs
{
    public const int MAX_IDS = 100;

    private const array COLUMNS = ['id', 'uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at'];

    /** `?job=` and `?queue=` search this far back: the prune window (queue:prune-failed --hours=336), older rows are leftovers. */
    public const int JOB_FILTER_DAYS = 14;

    /**
     * The job's class (`displayName`) read from the payload's text, without parsing it: a payload with `\u0000` (any
     * job with a private or protected property, serialized) makes `::json` and `::jsonb` fail, and one such row would
     * fail the whole query. Null when the payload isn't Laravel's JSON.
     */
    public const string JOB_SQL = <<<'SQL'
        replace(substring(payload from '"displayName":"((?:[^"\\]|\\.)*)"'), chr(92) || chr(92), chr(92))
        SQL;

    /**
     * Queued mail (Laravel's SendQueuedNotifications), matched in the payload's text the same way. The partial index
     * `failed_jobs_mail_failed_at_index` has exactly this predicate: change both together.
     */
    public const string MAIL_SQL = <<<'SQL'
        strpos(payload, '"commandName":"Illuminate\\Notifications\\SendQueuedNotifications"') > 0
        SQL;

    /** The workspace the job ran for (QueueTenancy's payload key), the same way. */
    public const string WORKSPACE_SQL = <<<'SQL'
        substring(payload from '"workspace_id":"([0-9a-fA-F-]{36})"')
        SQL;

    /** A filtered search's first time slice, and its bounds: halved when a slice is slow, doubled when it is quick. */
    public const int SLICE_SECONDS = 6 * 3600;

    public const int SLICE_MIN_SECONDS = 15 * 60;

    public const int SLICE_MAX_SECONDS = self::JOB_FILTER_DAYS * 86400;

    /**
     * A slice reads at most this many rows (plus those sharing the boundary second): the cost of a slice is its rows'
     * payloads (a TOAST fetch each, about 25 µs warm), whatever the time span, and a flood puts millions of rows in
     * minutes. The time size alone can't bound that (even 15 minutes of a flood is 80,000 rows, 2 s). Halved after a
     * timeout, down to SLICE_MIN_ROWS. The default of `trik.platform.failed_jobs_search.slice_rows`.
     */
    public const int SLICE_ROWS = 10000;

    public const int SLICE_MIN_ROWS = 250;

    public const int SLICE_MAX_ROWS = 40000;

    /** After a full slice the row cap is scaled to what would have taken this long (at most doubled or halved). */
    private const int TARGET_SLICE_MS = 300;

    private const int SLOW_SLICE_MS = 500;

    private const int QUICK_SLICE_MS = 100;

    /** Less budget than this left: the page ends (partial) rather than start a slice that can't finish. */
    private const int MIN_SLICE_MS = 50;

    /**
     * @param  (Closure(Connection, CarbonImmutable): void)|null  $beforeSlice  a test seam: runs inside each slice's
     *                                                                          transaction, after its statement timeout is set, with the slice's lower bound
     */
    public function __construct(private readonly ?Closure $beforeSlice = null) {}

    /**
     * Newest first. Without a filter: one page off the failed_at index. With `$job` (part of the job class,
     * case-sensitive) or `$queue` (exactly): see search().
     */
    public function list(?string $job, ?string $queue, int $perPage, ?Cursor $cursor): FailedJobsPage
    {
        if ($job === null && $queue === null) {
            /** @var CursorPaginator<int, stdClass> $page */
            $page = Catalog::table('failed_jobs')->select(...self::COLUMNS)
                ->orderByDesc('failed_at')->orderByDesc('id')->cursorPaginate($perPage, cursor: $cursor);

            return new FailedJobsPage(array_values($page->items()), $perPage, $page->nextCursor(), $page->previousCursor());
        }

        return $this->search($job, $queue, $perPage, $cursor);
    }

    /**
     * A filter that matches little reads every row in its range, and failed_jobs can hold millions (#504). So the
     * search walks the last JOB_FILTER_DAYS days newest first, in time slices (`failed_at >= lo and failed_at < hi`, on
     * the failed_at index), until it has a page, its time budget (`trik.platform.failed_jobs_search.budget_ms`) runs
     * out, or the window ends. Each slice runs under a statement timeout (the budget left, at most `slice_timeout_ms`);
     * a slice that takes too long ends the page as partial, with a cursor at the oldest moment fully searched, so
     * "keep searching" goes on from there. Only a search that can't finish even its smallest first slice answers 503.
     *
     * In a slice: `queue = ?` (an INCLUDE column of the index) first; then strpos() on the payload's text (the class as
     * the payload's JSON writes it), which rejects nearly every row about 20 times faster than the regex in JOB_SQL,
     * which then only confirms the match is the job's class. The slice size adapts (halved after a slow slice, doubled
     * after a quick one) and travels in the cursor, so the next page starts at the size that worked.
     *
     * The cursor is the list's (failed_at, id) cursor: after a full page, its last row; after a partial one, the oldest
     * second searched with id 0 (everything at or after it was read). No cursor once the window is searched through.
     */
    private function search(?string $job, ?string $queue, int $perPage, ?Cursor $cursor): FailedJobsPage
    {
        if ($cursor !== null && $cursor->pointsToPreviousItems()) {
            throw Problem::badRequest('invalid-cursor', 'The cursor is not valid. Start again from the first page.');
        }
        $started = hrtime(true);
        $budgetMs = max(1, (int) config('trik.platform.failed_jobs_search.budget_ms', 2000));
        $sliceCapMs = max(1, (int) config('trik.platform.failed_jobs_search.slice_timeout_ms', 1000));
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $floor = $now->subDays(self::JOB_FILTER_DAYS);
        $after = $cursor === null ? null : [CarbonImmutable::parse((string) $cursor->parameter('failed_at'), 'UTC')->utc()->startOfSecond(), (int) $cursor->parameter('id')];
        if ($after !== null && $after[0] > $now->addDay()) {
            $after = null; // a forged cursor in the future: from now, rather than walk empty slices towards it
        }
        $hint = $cursor?->toArray()['slice'] ?? null;
        $size = is_int($hint) && $hint >= self::SLICE_MIN_SECONDS && $hint <= self::SLICE_MAX_SECONDS ? $hint : self::SLICE_SECONDS;

        $upper = $after[0] ?? $now->addSecond(); // the newest moment not searched yet
        $first = true; // the first slice is bounded by the cursor (or open towards the future), the others by $upper
        $rows = [];
        $need = $perPage + 1;
        $progress = false;
        $partial = false;
        $rowsHint = $cursor?->toArray()['rows'] ?? null;
        $cap = is_int($rowsHint) && $rowsHint >= self::SLICE_MIN_ROWS && $rowsHint <= self::SLICE_MAX_ROWS ? $rowsHint : max(1, (int) config('trik.platform.failed_jobs_search.slice_rows', self::SLICE_ROWS));

        while ($upper > $floor) {
            $remaining = $budgetMs - intdiv(hrtime(true) - $started, 1_000_000);
            if ($remaining < self::MIN_SLICE_MS) {
                $partial = true;
                break;
            }
            $timeout = min($remaining, $sliceCapMs);
            $lo = $upper->subSeconds($size)->max($floor);
            $t0 = hrtime(true);
            try {
                [$found, $lo, $full] = $this->slice($job, $queue, $lo, $first ? null : $upper, $first ? $after : null, $need - count($rows), $timeout, $upper, $cap);
            } catch (QueryException $e) {
                if (($e->errorInfo[0] ?? null) !== '57014') { // query_canceled: the statement timeout
                    throw $e;
                }
                if (! $progress && $size <= self::SLICE_MIN_SECONDS && $cap <= self::SLICE_MIN_ROWS && $timeout >= $sliceCapMs) {
                    throw Problem::make(503, 'failed-jobs-filter-timeout', 'The filter took too long over this many failed jobs. Narrow it (a queue, more of the class name) or try again later.');
                }
                $size = max(self::SLICE_MIN_SECONDS, intdiv($size, 2));
                $cap = max(self::SLICE_MIN_ROWS, intdiv($cap, 2));
                if ($progress) {
                    $partial = true;
                    break;
                }

                continue; // nothing searched yet: try a smaller slice while the budget lasts
            }
            $ms = intdiv(hrtime(true) - $t0, 1_000_000);
            $progress = true;
            array_push($rows, ...$found);
            if (count($rows) >= $need) {
                break;
            }
            if ($full) { // the cap bounded this slice: size the next by what it took
                $cap = max(self::SLICE_MIN_ROWS, intdiv($cap, 2), min(self::SLICE_MAX_ROWS, $cap * 2, intdiv($cap * self::TARGET_SLICE_MS, max(1, $ms))));
            }
            $upper = $lo;
            $first = false;
            $size = $ms > self::SLOW_SLICE_MS ? max(self::SLICE_MIN_SECONDS, intdiv($size, 2))
                : ($ms < self::QUICK_SLICE_MS ? min(self::SLICE_MAX_SECONDS, $size * 2) : $size);
        }

        if (count($rows) >= $need) { // a full page: the next one starts after its last row
            $rows = array_slice($rows, 0, $perPage);
            $last = $rows[$perPage - 1];

            return new FailedJobsPage($rows, $perPage, new Cursor(['failed_at' => (string) $last->failed_at, 'id' => (int) $last->id, 'slice' => $size, 'rows' => $cap]),
                searchedBackTo: CarbonImmutable::parse((string) $last->failed_at, 'UTC'));
        }
        if ($partial) { // out of time: go on from the oldest moment searched (or, with nothing searched, from where this page began)
            [$at, $id] = $progress ? [$upper, 0] : [$after[0] ?? $upper, $after[1] ?? 0];

            return new FailedJobsPage($rows, $perPage, new Cursor(['failed_at' => $at->format('Y-m-d H:i:s'), 'id' => $id, 'slice' => $size, 'rows' => $cap]),
                searchedBackTo: $at, partial: true);
        }

        return new FailedJobsPage($rows, $perPage, null, searchedBackTo: $floor); // the whole window searched
    }

    /**
     * One slice, newest first, at most $limit rows: `failed_at` in [$lo, $hi) ($hi null: no upper bound), or before the
     * cursor's (failed_at, id) when $after is given.
     *
     * With `$job`, the slice's lower bound is raised to the failed_at of the $cap-th newest row of the span (an index-only
     * read of the failed_at index, about 1 ms for 10,000 entries) so that a slice never reads more than about $cap payloads.
     * A queue-only search skips that: its `queue = ?` rows are found without reading the payloads.
     *
     * @param  array{0: CarbonImmutable, 1: int}|null  $after
     * @return array{0: list<stdClass>, 1: CarbonImmutable, 2: bool} the rows, the slice's actual lower bound, and whether the row cap bounded it
     */
    private function slice(?string $job, ?string $queue, CarbonImmutable $lo, ?CarbonImmutable $hi, ?array $after, int $limit, int $timeoutMs, CarbonImmutable $upper, int $cap): array
    {
        return Catalog::transaction(function (Connection $db) use ($job, $queue, $lo, $hi, $after, $limit, $timeoutMs, $upper, $cap): array {
            $db->statement('set local statement_timeout = '.max(1, $timeoutMs));
            if ($this->beforeSlice !== null) {
                ($this->beforeSlice)($db, $lo);
            }
            $at = fn (CarbonImmutable $t): string => $t->format('Y-m-d H:i:s');
            $full = false;
            if ($job !== null) {
                $edge = Catalog::table('failed_jobs')->where('failed_at', '>=', $at($lo))->where('failed_at', '<=', $at($upper))
                    ->orderByDesc('failed_at')->offset($cap - 1)->limit(1)->value('failed_at');
                if ($edge !== null) {
                    $full = true;
                    $lo = $lo->max(CarbonImmutable::parse((string) $edge, 'UTC'));
                    if ($hi !== null && $lo >= $hi) { // more than $cap rows in one second: that second's rows, no empty slice
                        $lo = $hi->subSecond();
                    }
                }
            }
            $rows = Catalog::table('failed_jobs')->select(...self::COLUMNS)
                ->when($queue !== null, fn ($q) => $q->where('queue', $queue))
                ->where('failed_at', '>=', $at($lo))
                ->when($hi !== null, fn ($q) => $q->where('failed_at', '<', $at($hi ?? $lo)))
                ->when($after !== null, fn ($q) => $q->where('failed_at', '<=', $at($after[0] ?? $lo))
                    ->whereRaw('(failed_at, id) < (?::timestamp, ?::bigint)', [$at($after[0] ?? $lo), $after[1] ?? 0]))
                ->when($job !== null, fn ($q) => $q
                    ->whereRaw('strpos(payload, ?) > 0', [substr((string) json_encode((string) $job, JSON_UNESCAPED_UNICODE), 1, -1)])
                    ->whereRaw(self::JOB_SQL.' like ?', ['%'.addcslashes((string) $job, '%_\\').'%']))
                ->orderByDesc('failed_at')->orderByDesc('id')->limit($limit)->get();
            $db->statement('set local statement_timeout to default');

            return [array_values($rows->all()), $lo, $full];
        });
    }

    /** @return array<string, mixed> */
    public function present(stdClass $row): array
    {
        $payload = json_decode((string) $row->payload, true);
        $payload = is_array($payload) ? $payload : [];

        return [
            'id' => (string) $row->uuid,
            'job' => (string) ($payload['displayName'] ?? 'unknown'),
            'queue' => (string) $row->queue,
            'connection' => (string) $row->connection,
            'workspace_id' => isset($payload[QueueTenancy::PAYLOAD_KEY]) && is_string($payload[QueueTenancy::PAYLOAD_KEY]) ? $payload[QueueTenancy::PAYLOAD_KEY] : null,
            'attempts' => isset($payload['attempts']) ? (int) $payload['attempts'] : null,
            'error' => self::summary((string) $row->exception),
            'failed_at' => Carbon::parse((string) $row->failed_at)->utc()->toIso8601String(),
        ];
    }

    /**
     * Back onto their own queue. Returns the ids that existed (and were retried).
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function retry(array $ids): array
    {
        $found = $this->existing($ids);
        if ($found !== []) {
            Artisan::call('queue:retry', ['id' => $found]);
        }

        return $found;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> the ids that existed (and were forgotten)
     */
    public function forget(array $ids): array
    {
        $found = $this->existing($ids);
        $failer = app(FailedJobProviderInterface::class);
        foreach ($found as $id) {
            $failer->forget($id);
        }

        return $found;
    }

    /** The exception's first line, at most 300 characters, digit runs (phones, ids), WhatsApp's message ids and emails masked. */
    public static function summary(string $exception): string
    {
        $line = trim(strtok($exception, "\n") ?: '');
        $line = Redactor::messageIds($line); // before the digits: a WhatsApp id holds the customer's number
        $line = (string) preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '•@•', $line);
        $line = (string) preg_replace('/\d{6,}/', '•••', $line);

        return mb_substr($line, 0, 300);
    }

    /**
     * The exception's class only (the text before its message), for anything that leaves Trik HQ, such as an alert
     * email: the message can quote data a seller or their customer typed (a refused value, a phone number, a markdown
     * link), which summary()'s masking doesn't catch. Null when the text doesn't start with a class name.
     */
    public static function exceptionClass(string $exception): ?string
    {
        return preg_match('/^\s*([A-Za-z_\\\\][A-Za-z0-9_\\\\]{0,199})(?=:|\s+in\s|\s*$)/', $exception, $m) === 1 ? $m[1] : null;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function existing(array $ids): array
    {
        return array_values(Catalog::table('failed_jobs')->whereIn('uuid', $ids)->pluck('uuid')->map(fn ($id): string => (string) $id)->all());
    }
}
