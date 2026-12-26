<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Queue\CampaignQueue;
use App\Support\Sharding\Catalog;
use Modules\Platform\Application\Alerts\AlertSource;
use Modules\Platform\Domain\AlertLevel;
use Modules\Platform\Domain\FailedJobsReading;
use Modules\Workspaces\Application\SandboxWorkspaces;
use stdClass;

/**
 * Alerts when failed jobs keep growing (the 4.8 M-row flood went unnoticed for days). Run every minute by
 * `platform:watch`, from the scheduler (docs/architecture/notes/2026-12-failed-jobs-alert.md).
 *
 * Two signals, each a row in platform_alerts:
 * - `failed_jobs.rate`: failures in the last 5 minutes. 1 → warn, 25 → alert, an open alert closes under 10.
 * - `failed_jobs.total`: the rows kept (a pg_class estimate; while the statistics are unknown, after a TRUNCATE for
 *   example, a count that stops at the alert line). 100,000 → alert, closes under 80,000.
 *
 * Either alert, once someone was told, stays open at least `reminder_minutes` (60) after its last notice (the hold in
 * PlatformAlerts), so a rate that crosses and drops every few minutes emails each owner at most twice an hour. The
 * total uses the same hour rather than its daily reminder: a day-long hold would keep it open, and the dead man's
 * switch failing, for up to a day after the table was cleaned up.
 *
 * Every read is bounded: failed_jobs is on the catalog and can hold millions of rows, so nothing here counts or scans
 * the whole table. The window is bound from PHP in UTC (failed_at is `timestamp without time zone`, written in UTC),
 * never the database's now().
 *
 * One of `platform:watch`'s sources (OpsWatch, Alerts\AlertSource); run() is the same two checks on their own.
 */
final class FailedJobsWatch implements AlertSource
{
    public const int WINDOW_MINUTES = 5;

    public const string FAMILY = 'failed_jobs';

    public function __construct(
        private readonly PlatformAlerts $alerts,
        private readonly AlertChannels $channels,
        private readonly TableStats $tables,
        private readonly SandboxWorkspaces $sandboxes,
    ) {}

    /**
     * The two failed-jobs checks on their own, pinging the alert URL when neither is in alert. `platform:watch` runs
     * every source together instead (OpsWatch): its ping also waits for the other sources.
     *
     * @return array{rate: AlertLevel, total: AlertLevel, reading: FailedJobsReading}
     */
    public function run(): array
    {
        $reading = $this->measure();
        $data = $reading->toArray();
        $latest = fn (): ?string => $this->newestError();
        $hold = self::hold();

        $rate = $this->alerts->check(PlatformAlerts::RATE, fn (AlertLevel $now): AlertLevel => self::next(PlatformAlerts::RATE, $now, $data),
            $data, $hold, $hold, $latest);
        $total = $this->alerts->check(PlatformAlerts::TOTAL, fn (AlertLevel $now): AlertLevel => self::next(PlatformAlerts::TOTAL, $now, $data),
            $data, (int) config('trik.alerts.failed_jobs.total_reminder_hours', 24) * 3600, $hold, $latest);

        if ($rate !== AlertLevel::Alert && $total !== AlertLevel::Alert) {
            $this->channels->healthy(['state' => $rate->value, 'total_state' => $total->value, ...$data]);
        }

        return ['rate' => $rate, 'total' => $total, 'reading' => $reading];
    }

    public function family(): string
    {
        return self::FAMILY;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return [PlatformAlerts::RATE, PlatformAlerts::TOTAL];
    }

    /** @return array<string, array<string, mixed>> the same reading for both keys */
    public function read(): array
    {
        $data = $this->measure()->toArray();

        return [PlatformAlerts::RATE => $data, PlatformAlerts::TOTAL => $data];
    }

    /** @param array<string, mixed> $reading */
    public function rule(string $key, AlertLevel $current, array $reading): AlertLevel
    {
        return self::next($key, $current, $reading);
    }

    public function holdSeconds(string $key): int
    {
        return self::hold();
    }

    public function remindSeconds(string $key): int
    {
        return $key === PlatformAlerts::TOTAL ? (int) config('trik.alerts.failed_jobs.total_reminder_hours', 24) * 3600 : self::hold();
    }

    public function latestError(string $key): ?string
    {
        return $this->newestError();
    }

    /**
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    public function present(array $reading): array
    {
        return $reading; // HQ reads failed jobs through failedJobsSnapshot()
    }

    /**
     * A signal's next state from a reading (FailedJobsReading::toArray(), as platform_alerts.last_reading keeps it) and
     * the configured lines. Also what HQ's snapshot uses to tell a held alert from one that is still over its line.
     *
     * @param  array<string, mixed>  $reading
     */
    public static function next(string $key, AlertLevel $current, array $reading): AlertLevel
    {
        $c = (array) config('trik.alerts.failed_jobs');

        return $key === PlatformAlerts::TOTAL
            ? AlertLevel::forTotal($current, (int) ($reading['total_estimate'] ?? 0), (int) ($c['total'] ?? 100_000), (int) ($c['total_recover'] ?? 80_000))
            : AlertLevel::forRate($current, (int) ($reading['failed_last_5m'] ?? 0), (int) ($c['rate_5m'] ?? 25), (int) ($c['recover_5m'] ?? 10));
    }

    /** How long a notified alert (either one) stays open after its last notice: the rate's reminder interval. */
    public static function hold(): int
    {
        return (int) config('trik.alerts.failed_jobs.reminder_minutes', 60) * 60;
    }

    public function measure(): FailedJobsReading
    {
        $from = now()->utc()->subMinutes(self::WINDOW_MINUTES)->format('Y-m-d H:i:s');
        $limit = max(1, (int) config('trik.alerts.failed_jobs.sample', 1000));

        $byQueue = []; // one line for the queues of all campaigns, as HQ › Health has it
        foreach (Catalog::select("select case when starts_with(queue, ?) then 'campaigns' else queue end as queue, count(*) as n from failed_jobs where failed_at >= ? group by 1", [CampaignQueue::PREFIX, $from]) as $r) {
            /** @var stdClass $r */
            $byQueue[(string) $r->queue] = (int) $r->n;
        }

        $sample = [];
        $labWorkspaces = [];
        if ($byQueue !== []) {
            $rows = Catalog::select(
                'select queue, '.FailedJobs::JOB_SQL.' as job, '.FailedJobs::WORKSPACE_SQL.' as workspace_id
                 from failed_jobs where failed_at >= ? order by failed_at desc limit ?',
                [$from, $limit],
            );
            foreach ($rows as $r) {
                /** @var stdClass $r */
                $sample[] = ['queue' => (string) $r->queue, 'job' => $r->job !== null ? (string) $r->job : null, 'workspace_id' => $r->workspace_id !== null ? (string) $r->workspace_id : null];
            }
            $labWorkspaces = $this->sandboxes->ids();
        }

        $labQueue = (string) config('trik.lab.queue', 'default');
        $size = $this->tables->size('failed_jobs', (int) config('trik.alerts.failed_jobs.total', 100_000));

        return FailedJobsReading::from($byQueue, $sample, $labQueue !== 'default' && $labQueue !== '' ? $labQueue : null, $labWorkspaces, $limit, $size['rows'], $size['bytes']);
    }

    /**
     * The newest failure's exception class, for the email only: never its message, which can quote what a seller or
     * their customer typed, and the email leaves Trik HQ (HQ's failed-jobs list shows the masked first line).
     */
    private function newestError(): ?string
    {
        $from = now()->utc()->subDay()->format('Y-m-d H:i:s');
        $row = Catalog::selectOne('select left(exception, 300) as e from failed_jobs where failed_at >= ? order by failed_at desc limit 1', [$from]);

        return $row instanceof stdClass ? FailedJobs::exceptionClass((string) $row->e) : null;
    }
}
