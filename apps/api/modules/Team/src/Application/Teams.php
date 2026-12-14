<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Team\Infrastructure\Models\Team;
use Modules\Team\Infrastructure\Models\TeamMember;
use Modules\Team\Infrastructure\Models\TeamSettings;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Application\WorkspaceMembers;

/** Teams (#84): a name, members (people on the workspace's team) and an optional assignment rule of their own. */
final class Teams
{
    public const int MAX_TEAMS = 50;

    public function __construct(private readonly TenantContext $tenant, private readonly WorkspaceMembers $members, private readonly AuditLog $audit) {}

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $teams = Team::query()->orderBy('name')->orderBy('id')->get();
        $members = [];
        foreach (TeamMember::query()->whereIn('team_id', $teams->pluck('id'))->orderBy('created_at')->get() as $m) {
            $members[$m->team_id][] = $m->user_id;
        }

        return array_values($teams->map(fn (Team $t): array => $this->present($t, $members[$t->id] ?? []))->all());
    }

    /** @return array<string, mixed> */
    public function one(string $teamId): array
    {
        $team = Team::query()->findOrFail($teamId);

        $members = TeamMember::query()->where('team_id', $team->id)->orderBy('created_at')->get()->map(fn (TeamMember $m): string => $m->user_id);

        return $this->present($team, array_values($members->all()));
    }

    /**
     * @param  array{name?: string, member_ids?: list<string>, assignment_strategy?: string|null}  $data
     * @return array<string, mixed>
     */
    public function save(?string $teamId, array $data, string $actorId): array
    {
        if (isset($data['member_ids'])) {
            $unknown = array_diff($data['member_ids'], array_keys($this->members->all($this->tenant->require())));
            if ($unknown !== []) {
                throw Problem::invalid(['member_ids' => ['Not on this workspace\'s team: '.implode(', ', $unknown).'.']]);
            }
        }
        if ($teamId === null && Team::query()->count() >= self::MAX_TEAMS) {
            throw Problem::unprocessable('too-many-teams', 'A workspace can have up to '.self::MAX_TEAMS.' teams.');
        }

        try {
            $team = DB::transaction(function () use ($teamId, $data): Team {
                $team = $teamId === null ? new Team : Team::query()->lockForUpdate()->findOrFail($teamId);
                $team->fill(array_intersect_key($data, array_flip(['name', 'assignment_strategy'])));
                $team->save();
                TeamSettings::routingChanged($this->tenant->require());
                if (isset($data['member_ids'])) {
                    TeamMember::query()->where('team_id', $team->id)->whereNotIn('user_id', $data['member_ids'])->delete();
                    $now = now();
                    DB::table('team_team_members')->insertOrIgnore(array_map(fn (string $u): array => [
                        'team_id' => $team->id, 'workspace_id' => $this->tenant->require(), 'user_id' => $u, 'created_at' => $now,
                    ], array_values(array_unique($data['member_ids']))));
                }

                return $team;
            });
        } catch (UniqueConstraintViolationException) {
            throw Problem::invalid(['name' => ['Another team has this name.']]);
        }

        $this->audit->workspace($this->tenant->require(), $teamId === null ? 'team.created' : 'team.updated', $actorId, data: ['team_id' => $team->id, 'name' => $team->name]);

        return $this->one($team->id);
    }

    public function delete(string $teamId, string $actorId): void
    {
        $team = Team::query()->findOrFail($teamId);
        $team->delete(); // its conversations stay, without a team (on delete set null)
        TeamSettings::routingChanged($this->tenant->require());
        $this->audit->workspace($this->tenant->require(), 'team.deleted', $actorId, data: ['team_id' => $team->id, 'name' => $team->name]);
    }

    /**
     * @param  list<string>  $memberIds
     * @return array<string, mixed>
     */
    private function present(Team $team, array $memberIds): array
    {
        return [
            'id' => $team->id,
            'name' => $team->name,
            'assignment_strategy' => $team->assignment_strategy,
            'member_ids' => $memberIds,
            'created_at' => $team->created_at?->toIso8601String(),
        ];
    }
}
