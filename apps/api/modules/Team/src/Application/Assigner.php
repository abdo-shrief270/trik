<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Team\Domain\AgentStatus;
use Modules\Team\Domain\AssignmentStrategy;
use Modules\Team\Infrastructure\Models\Agent;
use Modules\Team\Infrastructure\Models\Team;
use Modules\Team\Infrastructure\Models\TeamMember;
use Modules\Team\Infrastructure\Models\TeamSettings;
use Modules\Workspaces\Application\WorkspaceMembers;

/**
 * Smart assignment (#58): an open, unassigned conversation goes to an agent who is online, on shift, under their
 * capacity and able to reply; in the conversation's team when it has one, with the team's rule or the workspace's
 * (off, round-robin, least busy). Nobody fits: it stays unassigned (the queue). One assignment at a time per workspace
 * (a transaction-scoped advisory lock), so concurrent conversations never overfill an agent or break the turn.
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
        $workspaceId = $this->tenant->require();

        return DB::transaction(function () use ($conversationId, $reason, $settings, $workspaceId): ?string {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['team-assign:'.$workspaceId]);

            $c = $this->conversations->find($conversationId);
            if ($c === null || $c['status'] !== 'open' || $c['assignee_id'] !== null) {
                return null;
            }
            $team = $c['team_id'] !== null ? Team::query()->find($c['team_id']) : null;
            $strategy = AssignmentStrategy::tryFrom((string) $team?->assignment_strategy) ?? $settings->strategy();
            if ($strategy === AssignmentStrategy::Off) {
                return null;
            }

            $pick = $this->pick($strategy, $team, $settings);
            if ($pick === null || ! $this->conversations->assign($conversationId, $pick, $reason)) {
                return null;
            }
            // the database's own clock (microseconds, always moving): the turn order never ties on a frozen app clock
            Agent::query()->whereKey($pick)->update(['last_assigned_at' => DB::raw('clock_timestamp()')]);

            return $pick;
        });
    }

    private function pick(AssignmentStrategy $strategy, ?Team $team, TeamSettings $settings): ?string
    {
        $eligible = [];
        foreach ($this->members->all($this->tenant->require()) as $userId => $access) {
            if ($this->registry->allows($access->grants, 'inbox.conversations.reply') && $this->registry->allows($access->grants, 'inbox.conversations.view')) {
                $eligible[] = (string) $userId;
            }
        }
        if ($team !== null) {
            $eligible = array_values(array_intersect($eligible, TeamMember::query()->where('team_id', $team->id)->pluck('user_id')->all()));
        }
        if ($eligible === []) {
            return null;
        }

        $agents = Agent::query()->whereIn('user_id', $eligible)->where('status', AgentStatus::Online->value)->get();
        $load = $this->conversations->openLoad(array_values($agents->map(fn (Agent $a): string => $a->user_id)->all()));
        $now = now();
        $candidates = $agents->filter(fn (Agent $a): bool => ($a->capacity === null || $load[$a->user_id] < $a->capacity)
            && $this->hours->agentCalendar($a->shift, $settings)->isOpen($now));

        $sorted = $candidates->sort(function (Agent $a, Agent $b) use ($strategy, $load): int {
            $turn = [$a->last_assigned_at?->format('Y-m-d H:i:s.u') ?? '', $a->user_id] <=> [$b->last_assigned_at?->format('Y-m-d H:i:s.u') ?? '', $b->user_id];

            if ($strategy === AssignmentStrategy::LeastBusy && $load[$a->user_id] !== $load[$b->user_id]) {
                return $load[$a->user_id] <=> $load[$b->user_id];
            }

            return $turn; // round-robin, and the tie-break: longest since their last conversation
        });

        return $sorted->first()?->user_id;
    }
}
