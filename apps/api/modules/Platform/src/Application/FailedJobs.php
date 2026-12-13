<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\QueueTenancy;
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

    /** `?job=` searches this far back: the prune window (queue:prune-failed --hours=336), older rows are leftovers. */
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

    /**
     * Newest first. `$job` is part of the job class, case-sensitive, over the last JOB_FILTER_DAYS days. A filter that
     * matches little reads every row in its range, so it is cheap first: strpos() on the payload's text (the class as
     * the payload's JSON writes it) rejects nearly every row, about 20 times faster than the regex in JOB_SQL, which
     * then only confirms the match is the job's class. Filtered lists give up after
     * `trik.platform.failed_jobs_filter_timeout_ms` (a 503 problem) rather than hold an Octane worker for minutes.
     *
     * @return CursorPaginator<int, stdClass>
     */
    public function list(?string $job, ?string $queue, int $perPage, ?Cursor $cursor): CursorPaginator
    {
        $page = function () use ($job, $queue, $perPage, $cursor): CursorPaginator {
            /** @var CursorPaginator<int, stdClass> $page */
            $page = Catalog::table('failed_jobs')->select('id', 'uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at')
                ->when($job !== null, fn ($q) => $q
                    ->where('failed_at', '>=', now()->utc()->subDays(self::JOB_FILTER_DAYS)->format('Y-m-d H:i:s'))
                    ->whereRaw('strpos(payload, ?) > 0', [substr((string) json_encode((string) $job, JSON_UNESCAPED_UNICODE), 1, -1)])
                    ->whereRaw(self::JOB_SQL.' like ?', ['%'.addcslashes((string) $job, '%_\\').'%']))
                ->when($queue !== null, fn ($q) => $q->where('queue', $queue))
                ->orderByDesc('failed_at')->orderByDesc('id')->cursorPaginate($perPage, cursor: $cursor);

            return $page;
        };
        if ($job === null && $queue === null) {
            return $page(); // the failed_at index, newest first: reads one page
        }

        try {
            return Catalog::transaction(function (Connection $db) use ($page): CursorPaginator {
                $db->statement('set local statement_timeout = '.max(1, (int) config('trik.platform.failed_jobs_filter_timeout_ms', 5000)));

                return $page();
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '57014') { // query_canceled: the statement timeout
                throw Problem::make(503, 'failed-jobs-filter-timeout', 'The filter took too long over this many failed jobs. Narrow it (a queue, more of the class name) or try again later.');
            }
            throw $e;
        }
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

    /** The exception's first line, at most 300 characters, digit runs (phones, ids) and emails masked. */
    public static function summary(string $exception): string
    {
        $line = trim(strtok($exception, "\n") ?: '');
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
