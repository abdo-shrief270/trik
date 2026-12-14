<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use App\Support\Sharding\Catalog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Modules\Platform\Application\ScheduleRecorder;
use Modules\Platform\Domain\AlertLevel;
use stdClass;

/**
 * `scheduler.overdue`: a critical scheduled task (`trik.alerts.scheduler.critical_tasks`, by command name) is late:
 * its next run was due over 5 minutes ago (platform_schedule_runs, which ScheduleRecorder keeps; a few dozen rows).
 * 150 s late → warn. A task still running, or skipped because its last run hasn't ended (withoutOverlapping), is late
 * too: that is the point. `platform:watch` is never one: when the scheduler stops, this watch stops with it, and the
 * alert URL's silence is the alert. A critical task with no row yet (never ran since the table was made) is listed as
 * unseen, and doesn't alert. Only rows of tasks in the schedule now count: a row left by a task taken out of it, or
 * scheduled with other arguments since (`queue:prune-failed --hours=336` → `--hours=168`), is never due again.
 */
final class SchedulerSource extends OpsSource
{
    public const string KEY = 'scheduler.overdue';

    private const string SELF = 'platform:watch';

    public function family(): string
    {
        return self::KEY;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return self::critical() !== [] ? [self::KEY] : [];
    }

    /** @return array<string, array<string, mixed>> */
    public function read(): array
    {
        $critical = self::critical();
        $scheduled = array_flip(array_map(ScheduleRecorder::name(...), app(Schedule::class)->events()));
        $now = now();
        $late = [];
        $seen = [];
        foreach (Catalog::table('platform_schedule_runs')->get(['task', 'next_due_at']) as $row) {
            /** @var stdClass $row */
            $command = strtok((string) $row->task, ' ');
            if (! is_string($command) || ! in_array($command, $critical, true) || ! isset($scheduled[(string) $row->task])) {
                continue;
            }
            $seen[$command] = true;
            if ($row->next_due_at === null) {
                continue;
            }
            $by = (int) Carbon::parse((string) $row->next_due_at)->diffInSeconds($now, false);
            if ($by > 0) {
                $late[] = ['task' => (string) $row->task, 'overdue_seconds' => $by];
            }
        }
        usort($late, fn (array $a, array $b): int => [$b['overdue_seconds'], $a['task']] <=> [$a['overdue_seconds'], $b['task']]);

        return [self::KEY => [
            'overdue_seconds' => $late !== [] ? $late[0]['overdue_seconds'] : 0,
            'tasks' => array_slice($late, 0, 10),
            'unseen' => array_values(array_diff($critical, array_keys($seen))),
        ]];
    }

    /** @param array<string, mixed> $reading */
    public function rule(string $key, AlertLevel $current, array $reading): AlertLevel
    {
        $alert = self::number('scheduler.alert_seconds', 300);

        return AlertLevel::forValue($current, (int) ($reading['overdue_seconds'] ?? 0), self::number('scheduler.warn_seconds', 150), $alert, $alert);
    }

    /**
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    public function present(array $reading): array
    {
        return [
            'overdue_seconds' => (int) ($reading['overdue_seconds'] ?? 0),
            'tasks' => array_values(array_map(fn (array $t): array => ['task' => (string) ($t['task'] ?? ''), 'overdue_seconds' => (int) ($t['overdue_seconds'] ?? 0)],
                array_filter((array) ($reading['tasks'] ?? []), 'is_array'))),
            'unseen' => array_values(array_map('strval', array_filter((array) ($reading['unseen'] ?? []), 'is_string'))),
        ];
    }

    /** @return list<string> */
    private static function critical(): array
    {
        $tasks = config('trik.alerts.scheduler.critical_tasks', []);

        return array_values(array_diff(array_filter(is_array($tasks) ? $tasks : [], fn (mixed $t): bool => is_string($t) && $t !== ''), [self::SELF]));
    }
}
