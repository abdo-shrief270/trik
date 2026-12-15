<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Analytics\Application\ReportSchedules;

/** Sends one due scheduled report (#227), in its workspace. Safe to run twice: the schedule's row lock and due check. */
final class SendScheduledReportJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 600;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly string $scheduleId) {}

    public function uniqueId(): string
    {
        return $this->scheduleId;
    }

    public function handle(ReportSchedules $schedules): void
    {
        $schedules->run($this->scheduleId);
    }
}
