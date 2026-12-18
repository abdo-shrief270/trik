<?php

declare(strict_types=1);

namespace Modules\Team\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Team\Application\Activity;
use Modules\Team\Application\AgentPresence;
use Modules\Team\Application\Assigner;
use Modules\Team\Application\ResponseTargets;
use Modules\Team\Domain\AgentStatus;
use Modules\Team\Infrastructure\Models\TeamSettings;
use Throwable;

/**
 * Every minute: agents who went quiet become away, then offline (#86); waits past their response target are marked
 * overdue and the inbox hears about it (#231); conversations waiting unassigned go to agents who have room now (the
 * backlog sweep, #544: Assigner::sweep). Reads across workspaces on each shard's owner connection (ids only,
 * through partial indexes), then acts inside each workspace. `--prune` (daily) drops automatic-message records older
 * than 30 days (the cooldown is at most 7 days) and activity days older than `team.activity_retention_days` (180, #280).
 */
final class TickCommand extends Command
{
    /** Waiting conversations assigned per workspace per tick (each under the workspace's assignment lock). */
    private const int SWEEP_BATCH = 100;

    protected $signature = 'team:tick {--prune} {--limit=5000}';

    protected $description = 'Auto-away agents and mark overdue conversations';

    public function handle(TenantContext $tenant, Shards $shards, AgentPresence $presence, ConversationRouting $conversations, Assigner $assigner): int
    {
        if ($this->option('prune')) {
            $pruned = 0;
            foreach ($shards->shardOwners() as $connection) {
                $pruned += DB::connection($connection)->delete("delete from team_auto_messages where created_at < now() - interval '30 days'");
            }
            $days = (int) config('team.activity_retention_days', 180);
            $activity = 0;
            foreach ($shards->shardOwners() as $connection) {
                $activity += Activity::prune(DB::connection($connection), $days);
            }
            $this->info("Pruned {$pruned} automatic-message record(s), {$activity} activity day(s).");

            return self::SUCCESS;
        }

        $limit = (int) $this->option('limit');
        $offline = AgentPresence::AUTO_OFFLINE_MINUTES;
        $changed = 0;
        $overdue = 0;

        foreach ($shards->shardOwners() as $connection) {
            $quiet = self::quietAgents(DB::connection($connection), $limit);
            foreach ($quiet as $row) {
                $tenant->run($row['workspace_id'], function () use ($presence, $row, $offline, &$changed): void {
                    $online = $row['status'] === AgentStatus::Online->value;
                    $minutes = $row['minutes'] + ($online ? 0 : $offline);
                    $changed += $presence->expire($row['user_id'], $online ? AgentStatus::Away : AgentStatus::Offline, $minutes) ? 1 : 0;
                });
            }

            $due = self::dueConversations(DB::connection($connection), $limit);
            $byWorkspace = [];
            foreach ($due as $row) {
                $byWorkspace[$row['workspace_id']][] = $row['id'];
            }
            foreach ($byWorkspace as $workspaceId => $ids) {
                $tenant->run($workspaceId, function () use ($conversations, $ids, $workspaceId, &$overdue): void {
                    $overdue += app(ResponseTargets::class)->recordBreaches($conversations->markOverdue($ids, $workspaceId));
                });
            }
        }

        // the queue (#544): after the moves above, conversations already waiting go to whoever has room now
        $swept = 0;
        foreach ($shards->shardOwners() as $connection) {
            foreach (self::backlogWorkspaces(DB::connection($connection), $limit) as $workspaceId) {
                try {
                    $swept += $tenant->run($workspaceId, fn (): int => $assigner->sweep(self::SWEEP_BATCH));
                } catch (Throwable $e) {
                    report($e); // one workspace's failure doesn't hold the others; the next tick tries again
                }
            }
        }

        $this->info("{$changed} agent(s) away or offline, {$overdue} conversation(s) overdue, {$swept} waiting conversation(s) assigned.");

        return self::SUCCESS;
    }

    /**
     * Agents to move (owner connection, across workspaces): online and silent past the workspace's auto-away minutes,
     * or away on their own and silent an hour more. Suspended workspaces wait.
     *
     * @return list<array{workspace_id: string, user_id: string, status: string, minutes: int}>
     */
    public static function quietAgents(Connection $db, int $limit): array
    {
        $default = TeamSettings::DEFAULT_AUTO_AWAY_MINUTES;
        $offline = AgentPresence::AUTO_OFFLINE_MINUTES;

        $rows = $db->select(<<<SQL
            select * from (
                select a.workspace_id, a.user_id, a.status, a.status_source, coalesce(a.last_seen_at, a.status_changed_at) as seen,
                       case when t.workspace_id is null then {$default} else t.auto_away_minutes end as minutes
                from team_agents a
                join workspaces w on w.id = a.workspace_id and w.suspended_at is null
                left join team_settings t on t.workspace_id = a.workspace_id
                where a.status <> 'offline'
            ) q
            where q.minutes is not null and (
                (q.status = 'online' and q.seen < ?::timestamptz - make_interval(mins => q.minutes))
                or (q.status = 'away' and q.status_source = 'auto' and q.seen < ?::timestamptz - make_interval(mins => q.minutes + {$offline}))
            )
            order by q.seen
            limit ?
            SQL, [$now = now()->toIso8601String(), $now, $limit]);

        return array_values(array_map(fn (object $row): array => [
            'workspace_id' => (string) ($r = (array) $row)['workspace_id'], 'user_id' => (string) $r['user_id'], 'status' => (string) $r['status'], 'minutes' => (int) $r['minutes'],
        ], $rows));
    }

    /**
     * Workspaces with a queue to sweep (owner connection, across workspaces): an online agent, a rule that assigns (the
     * workspace's or a team's strategy isn't off) and an open, unassigned conversation that isn't snoozed. Suspended
     * workspaces wait. Small: online agents first (team_agents_seen_idx), then two existence checks each.
     *
     * @return list<string>
     */
    public static function backlogWorkspaces(Connection $db, int $limit): array
    {
        $rows = $db->select(<<<'SQL'
            select a.workspace_id
            from team_agents a
            join workspaces w on w.id = a.workspace_id and w.suspended_at is null
            where a.status = 'online'
              and (exists (select 1 from team_settings t where t.workspace_id = a.workspace_id and t.assignment_strategy <> 'off')
                   or exists (select 1 from team_teams tt where tt.workspace_id = a.workspace_id and tt.assignment_strategy in ('round_robin', 'least_busy')))
              and exists (select 1 from inbox_conversations c where c.workspace_id = a.workspace_id and c.assignee_id is null and c.status = 'open'
                          and (c.snoozed_until is null or c.snoozed_until <= ?::timestamptz))
            group by a.workspace_id
            order by a.workspace_id
            limit ?
            SQL, [now()->toIso8601String(), $limit]);

        return array_values(array_map(fn (object $row): string => (string) ((array) $row)['workspace_id'], $rows));
    }

    /**
     * Waits past their response target, not marked yet (owner connection, the partial index on the due time).
     *
     * @return list<array{id: string, workspace_id: string}>
     */
    public static function dueConversations(Connection $db, int $limit): array
    {
        $rows = $db->select(<<<'SQL'
            select c.id, c.workspace_id
            from inbox_conversations c
            join workspaces w on w.id = c.workspace_id and w.suspended_at is null
            where c.awaiting_since is not null and c.response_breached_at is null and c.response_due_at <= ?::timestamptz
            order by c.response_due_at
            limit ?
            SQL, [now()->toIso8601String(), $limit]);

        return array_values(array_map(fn (object $row): array => ['id' => (string) ($r = (array) $row)['id'], 'workspace_id' => (string) $r['workspace_id']], $rows));
    }
}
