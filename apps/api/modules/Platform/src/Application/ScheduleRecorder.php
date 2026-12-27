<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Realtime\Live;
use App\Support\Sharding\Catalog;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Records each scheduled task's last run (#425) in platform_schedule_runs, from the scheduler's own events, with when
 * it is next due: Trik HQ shows a task that failed or stopped running. Best effort: recording never fails a task.
 * A task run in the background is recorded when it ends (ScheduledBackgroundTaskFinished, with its exit code), not when
 * the scheduler starts it.
 */
final class ScheduleRecorder
{
    public function starting(ScheduledTaskStarting $e): void
    {
        $this->write($e->task, ['started_at' => now()]);
    }

    public function finished(ScheduledTaskFinished $e): void
    {
        if ($e->task->runInBackground) {
            return; // this only says it was started: backgroundFinished() records the end
        }
        $this->write($e->task, [
            'finished_at' => now(), 'runtime_ms' => (int) round($e->runtime * 1000),
            'failed' => $e->task->exitCode !== null && $e->task->exitCode !== 0,
        ]);
    }

    /** A task run in the background ended (`schedule:finish`, in its own process), with its exit code. */
    public function backgroundFinished(ScheduledBackgroundTaskFinished $e): void
    {
        try {
            $started = Catalog::table('platform_schedule_runs')->where('task', self::name($e->task))->value('started_at');
            $runtime = $started !== null ? max(0, (int) Carbon::parse((string) $started)->diffInMilliseconds(now())) : null;
        } catch (Throwable $ex) {
            report($ex);
            $runtime = null;
        }
        $this->write($e->task, [
            'finished_at' => now(), 'runtime_ms' => $runtime,
            'failed' => $e->task->exitCode !== null && $e->task->exitCode !== 0,
        ]);
    }

    public function failed(ScheduledTaskFailed $e): void
    {
        $this->write($e->task, ['finished_at' => now(), 'failed' => true]);
    }

    /** `'/usr/bin/php' 'artisan' whatsapp:sweep --x` → `whatsapp:sweep --x`; a closure by its description. */
    public static function name(Event $task): string
    {
        $command = (string) $task->command;
        if ($command !== '' && preg_match("/artisan'?\\s+(.+)$/", $command, $m) === 1) {
            return mb_substr(trim(str_replace("'", '', $m[1])), 0, 200);
        }

        return mb_substr($task->description ?? ($command !== '' ? $command : 'closure'), 0, 200);
    }

    /** @param array<string, mixed> $values */
    private function write(Event $task, array $values): void
    {
        try {
            $failed = $values['failed'] ?? null;
            $before = $failed === null ? null : Catalog::table('platform_schedule_runs')->where('task', self::name($task))->value('failed');
            Catalog::table('platform_schedule_runs')->upsert([[
                'task' => self::name($task), 'expression' => $task->expression,
                'next_due_at' => $task->nextRunDate()->toDateTimeString(), 'updated_at' => now(), ...$values,
            ]], ['task'], ['expression', 'next_due_at', 'updated_at', ...array_keys($values)]);
            if ($failed !== null && (bool) $before !== $failed) {
                Live::staff('health'); // each run is written here, every minute: only a task that fails, or works again, is news
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
