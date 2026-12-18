<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Team\Application\Jobs\SweepBacklog;
use Modules\Team\Domain\AgentStatus;
use Modules\Team\Domain\AssignmentStrategy;
use Modules\Team\Infrastructure\Models\Agent;
use Modules\Team\Infrastructure\Models\Team;
use Modules\Team\Infrastructure\Models\TeamMember;
use Modules\Team\Infrastructure\Models\TeamSettings;
use Modules\Workspaces\Application\WorkspaceMembers;

/**
 * Smart assignment (#58): an open, unassigned conversation goes to an agent who is online, on shift, under their
 * capacity (theirs, else the workspace's default capacity) and able to reply; in the conversation's team when it has
 * one, with the team's rule or the workspace's (off, round-robin, least busy). Nobody fits: it stays unassigned (the
 * queue). One assignment at a time per workspace (a transaction-scoped advisory lock), so concurrent conversations never
 * overfill an agent or break the turn.
 *
 * The queue is swept too (sweep(), from team:tick every minute, #544): when an agent comes online or frees capacity,
 * the conversations already waiting go out, oldest wait first, by the same rules and under the same lock. A change that
 * may give someone room (an agent online, a capacity or shift change, the rules) queues a sweep at once (sweepSoon()).
 */
final class Assigner
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ConversationRouting $conversations,
        private readonly WorkspaceMembers $members,
        private readonly PermissionRegistry $registry,
        private readonly WorkingHours $hours,
    ) {}

    /** @return string|null the agent who got it */
    public function assign(string $conversationId, string $reason, ?TeamSettings $settings = null): ?string
    {
        $settings ??= TeamSettings::current();

        return DB::transaction(function () use ($conversationId, $reason, $settings): ?string {
            self::lock($this->tenant->require());

            $c = $this->conversations->find($conversationId);
            if ($c === null || $c['status'] !== 'open' || $c['assignee_id'] !== null) {
                return null;
            }
            $team = $c['team_id'] !== null ? Team::query()->find($c['team_id']) : null;
            $strategy = AssignmentStrategy::tryFrom((string) $team?->assignment_strategy) ?? $settings->strategy();
            if ($strategy === AssignmentStrategy::Off) {
                return null;
            }

            $pool = $this->pool($settings);
            $pick = $this->choose($strategy, $pool, $team !== null ? $this->teamMembers($team->id) : null, $settings);
            if ($pick === null || ! $this->conversations->assign($conversationId, $pick, $reason)) {
                return null;
            }
            $this->turn($pick);

            return $pick;
        });
    }

    /**
     * The backlog (#544): open, unassigned, not snoozed conversations that are already waiting, oldest wait first, go
     * to whoever has room now (an agent came online, finished a conversation, started their shift), by the rules of
     * assign(). Under the workspace's assignment lock, one batch of at most `$limit`: each conversation is re-read under
     * its row lock (a person who took it meanwhile wins), the load is kept up to date as it goes, and it stops as soon
     * as nobody has room. Only the queues someone can take from now are read (a team whose rule is off or whose members
     * are all busy never fills the batch and holds up the rest). Assignments by a person are never touched (only
     * unassigned conversations are read). Nothing
     * happens where no rule assigns (the workspace's and the teams' strategies are off).
     *
     * @return int conversations assigned
     */
    public function sweep(int $limit = 100): int
    {
        $settings = TeamSettings::current();

        return DB::transaction(function () use ($settings, $limit): int {
            self::lock($this->tenant->require());

            $pool = $this->pool($settings);
            if ($pool['agents'] === []) {
                return 0;
            }
            // only the queues someone can take from now (the workspace's, and each team's by its rule): a team whose
            // rule is off, or whose members are all busy, never fills the batch and starves the other queues
            $teams = Team::query()->get()->keyBy('id');
            $members = [];
            foreach (TeamMember::query()->whereIn('team_id', $teams->keys()->all())->get(['team_id', 'user_id']) as $m) {
                $members[(string) $m->team_id][] = (string) $m->user_id;
            }
            $strategies = [];
            foreach ($teams as $id => $team) {
                $strategy = AssignmentStrategy::tryFrom((string) $team->assignment_strategy) ?? $settings->strategy();
                if ($strategy !== AssignmentStrategy::Off && $this->choose($strategy, $pool, $members[$id] ?? [], $settings) !== null) {
                    $strategies[(string) $id] = $strategy;
                }
            }
            $withoutTeam = $settings->strategy() !== AssignmentStrategy::Off && $this->choose($settings->strategy(), $pool, null, $settings) !== null;
            if (! $withoutTeam && $strategies === []) {
                return 0;
            }

            $assigned = 0;
            foreach ($this->conversations->backlog($limit, $withoutTeam, array_keys($strategies)) as $c) {
                $teamId = $c['team_id'];
                $strategy = $teamId !== null ? ($strategies[$teamId] ?? null) : $settings->strategy();
                if ($strategy === null || $strategy === AssignmentStrategy::Off) {
                    continue;
                }
                $pick = $this->choose($strategy, $pool, $teamId !== null ? ($members[$teamId] ?? []) : null, $settings);
                if ($pick === null || ! $this->conversations->assign($c['id'], $pick, 'backlog')) {
                    continue;
                }
                $pool['load'][$pick]++;
                $at = $this->turn($pick);
                foreach ($pool['agents'] as $agent) {
                    if ($agent->user_id === $pick) {
                        $agent->last_assigned_at = $at;
                    }
                }
                $assigned++;
                if (! $this->anyRoom($pool, $settings)) {
                    break;
                }
            }

            return $assigned;
        });
    }

    /**
     * Someone may have room now (an agent came online, a capacity, shift or rule changed): one sweep of the backlog,
     * queued after the change commits (SweepBacklog, one per workspace at a time), only where a rule may assign (the
     * cached TeamSettings::anyRuleActs; the sweep itself checks the strategies). Owner decision 2026-12-18 (#544).
     */
    public static function sweepSoon(string $workspaceId): void
    {
        if (TeamSettings::anyRuleActs($workspaceId)) {
            SweepBacklog::dispatch($workspaceId)->afterCommit();
        }
    }

    /** The workspace's assignment lock, until the caller's transaction ends. */
    public static function lock(string $workspaceId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['team-assign:'.$workspaceId]);
    }

    /** An agent's capacity: their own, else the workspace's default; null = no limit. */
    public static function capacity(?Agent $agent, TeamSettings $settings): ?int
    {
        return $agent->capacity ?? $settings->default_capacity;
    }

    /**
     * Who may get conversations now: members who can view and reply, online and on shift, with their open load.
     *
     * @return array{agents: list<Agent>, load: array<string, int>}
     */
    private function pool(TeamSettings $settings): array
    {
        $eligible = [];
        foreach ($this->members->all($this->tenant->require()) as $userId => $access) {
            if ($this->registry->allows($access->grants, 'inbox.conversations.reply') && $this->registry->allows($access->grants, 'inbox.conversations.view')) {
                $eligible[] = (string) $userId;
            }
        }
        if ($eligible === []) {
            return ['agents' => [], 'load' => []];
        }
        $now = now();
        $agents = array_values(Agent::query()->whereIn('user_id', $eligible)->where('status', AgentStatus::Online->value)->get()
            ->filter(fn (Agent $a): bool => $this->hours->agentCalendar($a->shift, $settings)->isOpen($now))->all());

        return ['agents' => $agents, 'load' => $this->conversations->openLoad(array_map(fn (Agent $a): string => $a->user_id, $agents))];
    }

    /**
     * @param  array{agents: list<Agent>, load: array<string, int>}  $pool
     * @param  list<string>|null  $team  the conversation's team's members, when it has a team
     */
    private function choose(AssignmentStrategy $strategy, array $pool, ?array $team, TeamSettings $settings): ?string
    {
        $load = $pool['load'];
        $candidates = array_filter($pool['agents'], function (Agent $a) use ($team, $load, $settings): bool {
            $capacity = self::capacity($a, $settings);

            return ($team === null || in_array($a->user_id, $team, true)) && ($capacity === null || $load[$a->user_id] < $capacity);
        });

        usort($candidates, function (Agent $a, Agent $b) use ($strategy, $load): int {
            $turn = [$a->last_assigned_at?->format('Y-m-d H:i:s.u') ?? '', $a->user_id] <=> [$b->last_assigned_at?->format('Y-m-d H:i:s.u') ?? '', $b->user_id];

            if ($strategy === AssignmentStrategy::LeastBusy && $load[$a->user_id] !== $load[$b->user_id]) {
                return $load[$a->user_id] <=> $load[$b->user_id];
            }

            return $turn; // round-robin, and the tie-break: longest since their last conversation
        });

        return ($candidates[0] ?? null)?->user_id;
    }

    /** @param array{agents: list<Agent>, load: array<string, int>} $pool */
    private function anyRoom(array $pool, TeamSettings $settings): bool
    {
        foreach ($pool['agents'] as $a) {
            $capacity = self::capacity($a, $settings);
            if ($capacity === null || $pool['load'][$a->user_id] < $capacity) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function teamMembers(string $teamId): array
    {
        return array_values(array_map('strval', TeamMember::query()->where('team_id', $teamId)->pluck('user_id')->all()));
    }

    /**
     * The agent's turn moves on: the database's own clock (microseconds, always moving), so the turn order never ties on
     * a frozen app clock. Returns the new time.
     */
    private function turn(string $userId): Carbon
    {
        $row = DB::selectOne('update team_agents set last_assigned_at = clock_timestamp() where workspace_id = ?::uuid and user_id = ?::uuid returning last_assigned_at',
            [$this->tenant->require(), $userId]);

        return Carbon::parse((string) $row?->last_assigned_at);
    }
}
