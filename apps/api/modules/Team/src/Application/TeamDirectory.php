<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Inbox\TeamDirectory as TeamDirectoryContract;
use Modules\Team\Infrastructure\Models\Team;

/** The inbox checks a conversation's team here (active workspace, row-level security). */
final class TeamDirectory implements TeamDirectoryContract
{
    public function exists(string $teamId): bool
    {
        return Team::query()->whereKey($teamId)->exists();
    }
}
