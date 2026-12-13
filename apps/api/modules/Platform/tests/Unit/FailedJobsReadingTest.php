<?php

declare(strict_types=1);

use Modules\Platform\Domain\FailedJobsReading;

const FJR_LAB_WS = '0193a0b2-0000-7000-8000-00000000000a';

/** @return list<array{queue: string, job: string|null, workspace_id: string|null}> */
function fjrRows(int $n, string $job, string $queue = 'default', ?string $ws = null): array
{
    return array_fill(0, $n, ['queue' => $queue, 'job' => $job, 'workspace_id' => $ws]);
}

it('keeps the 3 jobs that failed most, with the lab\'s share, and names a payload it could not read "unknown"', function (): void {
    $sample = [
        ...fjrRows(5, 'App\\Jobs\\A'),
        ...fjrRows(2, 'App\\Jobs\\A', 'lab'),
        ...fjrRows(4, 'App\\Jobs\\B', 'default', FJR_LAB_WS),
        ...fjrRows(1, 'App\\Jobs\\B'),
        ...fjrRows(3, 'App\\Jobs\\C'),
        ...fjrRows(1, 'App\\Jobs\\D'),
        ['queue' => 'default', 'job' => null, 'workspace_id' => null],
        ['queue' => 'default', 'job' => '', 'workspace_id' => null],
    ];
    $r = FailedJobsReading::from(['default' => 15, 'lab' => 2], $sample, 'lab', [FJR_LAB_WS], 1000, 12_345, 8192);

    expect($r->lastFiveMinutes)->toBe(17)
        ->and($r->topJobs)->toBe([
            ['job' => 'App\\Jobs\\A', 'count' => 7, 'lab' => 2],
            ['job' => 'App\\Jobs\\B', 'count' => 5, 'lab' => 4],
            ['job' => 'App\\Jobs\\C', 'count' => 3, 'lab' => 0],
        ])
        ->and($r->byQueue)->toBe([['queue' => 'default', 'count' => 15, 'lab' => false], ['queue' => 'lab', 'count' => 2, 'lab' => true]])
        ->and($r->sampled)->toBeFalse()
        ->and($r->totalEstimate)->toBe(12_345)
        ->and($r->totalBytes)->toBe(8192);

    $unknown = FailedJobsReading::from(['default' => 2], [['queue' => 'default', 'job' => null, 'workspace_id' => null]], null, [], 1000, null, 0);
    expect($unknown->topJobs)->toBe([['job' => 'unknown', 'count' => 1, 'lab' => 0]]);
});

it('says when the top jobs come from a sample (more failures than it reads)', function (): void {
    $r = FailedJobsReading::from(['default' => 1500, 'lab' => 10], fjrRows(1000, 'App\\Jobs\\A'), 'lab', [], 1000, null, 0);

    expect($r->sampled)->toBeTrue()->and($r->lastFiveMinutes)->toBe(1510)->and($r->topJobs[0]['count'])->toBe(1000);
});

it('labels nothing by queue when the lab shares the default queue', function (): void {
    $r = FailedJobsReading::from(['default' => 3], fjrRows(3, 'App\\Jobs\\A'), null, [], 1000, null, 0);

    expect($r->byQueue)->toBe([['queue' => 'default', 'count' => 3, 'lab' => false]])->and($r->topJobs[0]['lab'])->toBe(0);
});

it('keeps counts, queue names and job class names only', function (): void {
    $r = FailedJobsReading::from(['default' => 1], fjrRows(1, 'App\\Jobs\\A', 'default', FJR_LAB_WS), null, [], 1000, 10, 100);

    expect(array_keys($r->toArray()))->toBe(['failed_last_5m', 'by_queue', 'top_jobs', 'sampled', 'total_estimate', 'total_bytes'])
        ->and(json_encode($r->toArray()))->not->toContain(FJR_LAB_WS);
});
