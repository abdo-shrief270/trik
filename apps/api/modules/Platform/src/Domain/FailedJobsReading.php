<?php

declare(strict_types=1);

namespace Modules\Platform\Domain;

/**
 * What the failed-jobs watch saw in one run: counts, queue names and job class names only. Never a payload, an
 * exception's text, a workspace's data.
 *
 * - `lastFiveMinutes`, `byQueue`: every failure in the window (exact).
 * - `topJobs`: the 3 jobs that failed most among the newest `sample` failures of the window (`sampled` when the window
 *   held more). `lab` counts the System Lab's share (its queue, or a sandbox workspace): counted and labelled, not
 *   left out.
 * - `totalEstimate`: the rows kept, from Postgres' statistics (counted up to the alert line while they're unknown, see
 *   TableStats); `totalBytes` its size.
 */
final readonly class FailedJobsReading
{
    /**
     * @param  list<array{queue: string, count: int, lab: bool}>  $byQueue  most failures first
     * @param  list<array{job: string, count: int, lab: int}>  $topJobs
     */
    public function __construct(
        public int $lastFiveMinutes,
        public array $byQueue,
        public array $topJobs,
        public bool $sampled,
        public int $totalEstimate,
        public int $totalBytes,
    ) {}

    /**
     * @param  array<string, int>  $byQueue  failures per queue in the window
     * @param  list<array{queue: string, job: string|null, workspace_id: string|null}>  $sample  the newest failures
     * @param  string|null  $labQueue  the System Lab's own queue (null when it shares one with real work)
     * @param  list<string>  $labWorkspaces  sandbox workspace ids
     */
    public static function from(array $byQueue, array $sample, ?string $labQueue, array $labWorkspaces, int $sampleLimit, int $totalEstimate, int $totalBytes): self
    {
        $lab = array_flip($labWorkspaces);
        /** @var array<string, array{job: string, count: int, lab: int}> $jobs */
        $jobs = [];
        foreach ($sample as $row) {
            $job = $row['job'] !== null && $row['job'] !== '' ? mb_substr($row['job'], 0, 200) : 'unknown';
            $jobs[$job] ??= ['job' => $job, 'count' => 0, 'lab' => 0];
            $jobs[$job]['count']++;
            if (($labQueue !== null && $row['queue'] === $labQueue) || ($row['workspace_id'] !== null && isset($lab[$row['workspace_id']]))) {
                $jobs[$job]['lab']++;
            }
        }
        usort($jobs, fn (array $a, array $b): int => [$b['count'], $a['job']] <=> [$a['count'], $b['job']]);
        $queues = [];
        foreach ($byQueue as $queue => $n) {
            $queues[] = ['queue' => (string) $queue, 'count' => $n, 'lab' => $labQueue !== null && (string) $queue === $labQueue];
        }
        usort($queues, fn (array $a, array $b): int => [$b['count'], $a['queue']] <=> [$a['count'], $b['queue']]);
        $total = array_sum($byQueue);

        return new self($total, $queues, array_slice($jobs, 0, 3), $total > $sampleLimit, $totalEstimate, $totalBytes);
    }

    /** @return array<string, mixed> what platform_alerts.last_reading keeps */
    public function toArray(): array
    {
        return [
            'failed_last_5m' => $this->lastFiveMinutes,
            'by_queue' => $this->byQueue,
            'top_jobs' => $this->topJobs,
            'sampled' => $this->sampled,
            'total_estimate' => $this->totalEstimate,
            'total_bytes' => $this->totalBytes,
        ];
    }
}
