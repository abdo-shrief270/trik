<?php

declare(strict_types=1);

namespace Modules\Analytics\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Analytics\Infrastructure\Models\ReportSchedule;
use Modules\Analytics\Infrastructure\Notifications\ScheduledReportNotice;
use Modules\Team\Application\Targets;
use Modules\Workspaces\Application\MailRecipients;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Modules\Workspaces\Application\WorkspaceLocale;
use Modules\Workspaces\Application\WorkspaceMembers;

/**
 * Scheduled reports (#227): a report emailed as a CSV attachment, weekly (Monday 09:00, the last Monday–Sunday) or
 * monthly (the 1st, 09:00, the last month), in the workspace's time zone, to members who may still see reports when it
 * goes. Inside the workspace.
 */
final class ReportSchedules
{
    public function __construct(
        private readonly WorkspaceMembers $members,
        private readonly PermissionRegistry $permissions,
        private readonly WorkspaceLocale $locale,
        private readonly Reports $reports,
        private readonly MailRecipients $recipients,
    ) {}

    /**
     * Members (of the given ids) who may see reports.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function allowedRecipients(string $workspaceId, array $userIds): array
    {
        $members = $this->members->all($workspaceId);

        return array_values(array_filter(array_values(array_unique($userIds)), fn (string $id): bool => isset($members[$id])
            && $this->permissions->allows($members[$id]->grants, Digest::PERMISSION)));
    }

    /**
     * @param  list<string>  $userIds
     *
     * @throws Problem 422 when a recipient isn't a member who may see reports
     */
    public function checkRecipients(string $workspaceId, array $userIds): void
    {
        $bad = array_values(array_diff(array_unique($userIds), $this->allowedRecipients($workspaceId, $userIds)));
        if ($bad !== []) {
            throw Problem::invalid(['recipients' => ['Each recipient must be a member of this workspace who may see reports.']]);
        }
    }

    /** The next run after $after: Monday or the 1st at the digest hour, in the zone. */
    public function nextRun(string $frequency, string $timezone, ?CarbonImmutable $after = null): CarbonImmutable
    {
        $now = ($after ?? CarbonImmutable::now())->setTimezone($timezone);
        $hour = Digest::hour();
        $next = $frequency === 'monthly'
            ? $now->startOfMonth()->setTime($hour, 0)
            : $now->startOfWeek(CarbonImmutable::MONDAY)->setTime($hour, 0);
        while ($next->lessThanOrEqualTo($now)) {
            $next = $frequency === 'monthly' ? $next->addMonthNoOverflow()->startOfMonth()->setTime($hour, 0) : $next->addWeek();
        }

        return $next->utc();
    }

    /** The period a run at $at covers: the last whole week (Monday–Sunday) or month before it. */
    public static function period(string $frequency, CarbonImmutable $at, string $timezone): ReportRange
    {
        $local = $at->setTimezone($timezone)->startOfDay();
        [$from, $to] = $frequency === 'monthly'
            ? [$local->subMonthNoOverflow()->startOfMonth(), $local->subMonthNoOverflow()->endOfMonth()->startOfDay()]
            : [$local->startOfWeek(CarbonImmutable::MONDAY)->subWeek(), $local->startOfWeek(CarbonImmutable::MONDAY)->subDay()];

        return ReportRange::of($from->toDateString(), $to->toDateString(), $timezone);
    }

    /**
     * Sends a due schedule once: under its row's lock, re-checks it is due, emails the CSV to the recipients who may
     * still see reports, and moves next_run_at on, in one transaction (the emails are queued after commit). Returns how
     * many it went to (null: not due).
     */
    public function run(string $scheduleId): ?int
    {
        return DB::transaction(function () use ($scheduleId): ?int {
            $schedule = ReportSchedule::query()->lockForUpdate()->find($scheduleId);
            if ($schedule === null || ! $schedule->enabled || $schedule->next_run_at->isFuture()) {
                return null;
            }
            if (app(SandboxWorkspaces::class)->is($schedule->workspace_id)) {
                return null; // a System Lab workspace emails nobody (the tick skips it too, as it skips its digest)
            }
            $tz = $this->locale->timezone($schedule->workspace_id);
            $at = CarbonImmutable::instance($schedule->next_run_at);
            $range = self::period($schedule->frequency, $at, $tz);
            $filters = ['from' => $range->fromDay, 'to' => $range->toDay];
            $ids = $this->allowedRecipients($schedule->workspace_id, array_values($schedule->recipients));
            $emails = $ids === [] ? [] : Catalog::table('users')->whereIn('id', $ids)->whereNotNull('email_verified_at')->pluck('email', 'id')->all();
            $name = (string) Catalog::table('workspaces')->where('id', $schedule->workspace_id)->value('name');
            $file = "trik-{$schedule->report}-{$range->fromDay}-{$range->toDay}.csv";
            // the agents report's confirmed revenue: everyone's for `team.commission.view_all`, else the recipient's own
            // (owner decision 2026-12-18), so each such recipient gets their own file
            $members = $schedule->report === 'agents' ? $this->members->all($schedule->workspace_id) : [];
            $files = [];
            $summary = [];
            $people = [];
            foreach ($this->recipients->of($schedule->workspace_id, $emails) as $person) {
                $people[$person->email] = $person;
            }
            $setBy = $schedule->created_by === null ? '' : (string) Catalog::table('users')->where('id', $schedule->created_by)->value('name');
            $sent = [];
            foreach ($emails as $id => $email) {
                $email = mb_strtolower((string) $email);
                if (isset($sent[$email])) {
                    continue;
                }
                $sent[$email] = true;
                $revenueOf = $schedule->report === 'agents' && ! (isset($members[(string) $id]) && $this->permissions->allows($members[(string) $id]->grants, Targets::VIEW_ALL))
                    ? (string) $id : null;
                $key = $revenueOf ?? '';
                if (! isset($files[$key])) {
                    $table = $this->reports->table($schedule->report, $schedule->workspace_id, $filters, $revenueOf);
                    $files[$key] = CsvFile::render($table['columns'], $table['rows']);
                    if ($schedule->report === 'funnel') { // its first row is the total
                        $summary = array_map(intval(...), array_diff_key($table['rows'][0] ?? [], ['group' => true]));
                    }
                }
                $notice = new ScheduledReportNotice($name, $schedule->report, $schedule->frequency, $range->fromDay, $range->toDay, $file, $files[$key]);
                $notice->setBy = $setBy;
                $notice->summary = $summary;
                Notification::route('mail', $email)->notify($notice->to($people[$email]->name, $people[$email]->locale));
            }
            $schedule->forceFill(['last_sent_at' => now(), 'next_run_at' => $this->nextRun($schedule->frequency, $tz, CarbonImmutable::now())])->save();

            return count($emails);
        });
    }
}
