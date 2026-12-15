<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Identity\UserLookup;
use App\Support\Tenancy\TenantContext;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Team\Domain\AgentStatus;
use Modules\Team\Domain\WeeklyHours;
use Modules\Team\Infrastructure\Models\Agent;
use Modules\Team\Infrastructure\Models\TeamMember;
use Modules\Team\Infrastructure\Models\TeamSettings;
use Modules\Workspaces\Application\WorkspaceMembers;

/**
 * The team panel (#86): every member who can answer conversations, with their status, load against capacity, shift
 * and teams. A fixed number of queries whatever the team's size.
 */
final class AgentRoster
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WorkspaceMembers $members,
        private readonly PermissionRegistry $registry,
        private readonly UserLookup $users,
        private readonly ConversationRouting $conversations,
        private readonly WorkingHours $hours,
    ) {}

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $members = array_filter($this->members->all($this->tenant->require()), fn ($a): bool => $this->registry->allows($a->grants, 'inbox.conversations.reply'));

        return $this->present(array_map('strval', array_keys($members)), array_map(fn ($a): string => $a->role, $members));
    }

    /** @return array<string, mixed>|null */
    public function one(string $userId): ?array
    {
        $access = $this->members->all($this->tenant->require())[$userId] ?? null;

        return $access === null ? null : $this->present([$userId], [$userId => $access->role])[0];
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, string>  $roles
     * @return list<array<string, mixed>>
     */
    private function present(array $ids, array $roles): array
    {
        $agents = Agent::query()->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $teams = TeamMember::query()->whereIn('user_id', $ids)->get()->groupBy('user_id');
        $load = $this->conversations->openLoad($ids);
        $people = $this->users->find($ids);
        $settings = TeamSettings::current();
        $now = now();

        return array_map(function (string $id) use ($agents, $teams, $load, $people, $roles, $settings, $now): array {
            /** @var Agent|null $agent */
            $agent = $agents->get($id);

            return [
                'user_id' => $id,
                'name' => $people[$id]['name'] ?? null,
                'role' => $roles[$id] ?? null,
                'status' => ($agent->status ?? AgentStatus::Offline)->value,
                'status_source' => $agent->status_source ?? 'manual',
                'status_changed_at' => $agent?->status_changed_at?->toIso8601String(),
                'last_seen_at' => $agent?->last_seen_at?->toIso8601String(),
                'capacity' => $agent?->capacity,
                // what assignment uses: their own capacity, else the workspace's default (null = no limit)
                'effective_capacity' => Assigner::capacity($agent, $settings),
                'open_conversations' => $load[$id] ?? 0,
                'shift' => $agent?->shift === null ? null : WeeklyHours::fromArray($agent->shift)->toArray(),
                'on_shift' => $this->hours->agentCalendar($agent?->shift, $settings)->isOpen($now),
                'team_ids' => array_values(array_map('strval', $teams->get($id)?->pluck('team_id')->all() ?? [])),
            ];
        }, $ids);
    }
}
