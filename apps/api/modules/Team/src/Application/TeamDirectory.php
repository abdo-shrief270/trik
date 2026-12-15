<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Inbox\TeamDirectory as TeamDirectoryContract;
use Modules\Team\Infrastructure\Models\Team;
use Modules\Team\Infrastructure\Models\TeamMember;

/** The inbox checks a conversation's team here (active workspace, row-level security). */
final class TeamDirectory implements TeamDirectoryContract
{
    public function exists(string $teamId): bool
    {
        return Team::query()->whereKey($teamId)->exists();
    }

    /** Is this person in the team (the call queue's team, #193)? */
    public function isMember(string $teamId, string $userId): bool
    {
        return TeamMember::query()->where('team_id', $teamId)->where('user_id', $userId)->exists();
    }
}
