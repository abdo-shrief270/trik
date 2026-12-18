<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Features\Features;
use App\Support\Identity\UserLookup;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Workspaces\Application\WorkspaceLocale;
use stdClass;

/**
 * Agent activity (#280), privacy first. What is recorded, per agent and day (the workspace's time zone): when the app
 * was first and last open, and the minutes it was open, counted from the app's heartbeat (`POST
 * /team/agents/me/heartbeat`, once a minute while a tab is open; a gap over 3 minutes counts as away). Nothing else:
 * no keystrokes, mouse, screen, page or message content, no location. Recorded only while the workspace has the
 * `supervision` feature; agents see their own, supervisors their team's; rows older than
 * `team.activity_retention_days` (180) are deleted daily (`team:tick --prune`).
 */
final class Activity
{
    public const int GAP_MINUTES = 3;

    public function __construct(private readonly TenantContext $tenant, private readonly WorkspaceLocale $locale, private readonly UserLookup $users) {}

    /** The app is open for this person now. One statement. */
    public function touch(string $userId): void
    {
        $ws = $this->tenant->require();
        if (! Features::enabled('supervision', $ws)) {
            return;
        }
        $now = now()->utc()->format('Y-m-d H:i:s.uP');
        DB::statement(
            'with t as (select ?::timestamptz as at)'
            .' insert into team_activity_days as d (workspace_id, user_id, day, first_seen_at, last_seen_at, active_minutes)'
            .' select ?::uuid, ?::uuid, (t.at at time zone ?)::date, t.at, t.at, 1 from t'
            .' on conflict (workspace_id, user_id, day) do update set last_seen_at = greatest(d.last_seen_at, excluded.last_seen_at), active_minutes = d.active_minutes'
            .' + case when excluded.last_seen_at <= d.last_seen_at then 0'
            // the clock minutes since the last heartbeat (not the elapsed time rounded up): heartbeats within one minute,
            // from two tabs or sent on purpose, add nothing, so active time never runs faster than the clock
            .' when excluded.last_seen_at - d.last_seen_at <= make_interval(mins => ?)'
            .' then (floor(extract(epoch from excluded.last_seen_at) / 60) - floor(extract(epoch from d.last_seen_at) / 60))::int else 1 end',
            [$now, $ws, $userId, $this->locale->timezone($ws), self::GAP_MINUTES],
        );
    }

    /**
     * Days between two days (inclusive), newest first; one person or everyone.
     *
     * @return list<array{user_id: string, name: string|null, day: string, first_seen_at: string, last_seen_at: string, active_minutes: int}>
     */
    public function days(string $fromDay, string $toDay, ?string $userId): array
    {
        $rows = DB::table('team_activity_days')->where('workspace_id', $this->tenant->require())
            ->whereBetween('day', [$fromDay, $toDay])->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->orderByDesc('day')->orderBy('user_id')->limit(5000)->get()->all();
        $people = $this->users->find(array_values(array_unique(array_map(fn (stdClass $r): string => (string) $r->user_id, $rows))));

        return array_values(array_map(fn (stdClass $r): array => [
            'user_id' => (string) $r->user_id,
            'name' => $people[(string) $r->user_id]['name'] ?? null,
            'day' => (string) $r->day,
            'first_seen_at' => Carbon::parse($r->first_seen_at)->utc()->toIso8601String(),
            'last_seen_at' => Carbon::parse($r->last_seen_at)->utc()->toIso8601String(),
            'active_minutes' => (int) $r->active_minutes,
        ], $rows));
    }

    /**
     * Deletes days older than the retention, on one shard (owner connection: every workspace), in batches of `$batch`
     * rows (short statements, short locks, however much is due, e.g. after the retention was shortened).
     */
    public static function prune(ConnectionInterface $owner, int $days, int $batch = 5000): int
    {
        $before = now()->subDays(max(1, $days))->toDateString();
        $total = 0;
        do {
            $deleted = $owner->delete('delete from team_activity_days where ctid = any(array(select ctid from team_activity_days where day < ? limit ?))', [$before, max(1, $batch)]);
            $total += $deleted;
        } while ($deleted >= max(1, $batch));

        return $total;
    }
}
