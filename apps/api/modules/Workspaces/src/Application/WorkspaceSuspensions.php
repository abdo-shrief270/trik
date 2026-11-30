<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Suspending a workspace (#423), for the Platform module. Its routes answer 423, nothing is sent from it and its
 * confirmations wait; incoming messages are still stored. Reactivating undoes all of that: nothing is lost.
 */
final class WorkspaceSuspensions
{
    public function suspend(string $workspaceId, string $reason): void
    {
        $this->set($workspaceId, ['suspended_at' => now(), 'suspended_reason' => mb_substr($reason, 0, 500)]);
    }

    public function reactivate(string $workspaceId): void
    {
        $this->set($workspaceId, ['suspended_at' => null, 'suspended_reason' => null]);
    }

    /** @return array{suspended_at: string|null, suspended_reason: string|null} */
    public function state(string $workspaceId): array
    {
        $row = DB::table('workspaces')->where('id', $workspaceId)->first(['suspended_at', 'suspended_reason']);
        if ($row === null) {
            throw new InvalidArgumentException('No such workspace.');
        }

        return [
            'suspended_at' => $row->suspended_at !== null ? Carbon::parse((string) $row->suspended_at)->toIso8601String() : null,
            'suspended_reason' => $row->suspended_reason !== null ? (string) $row->suspended_reason : null,
        ];
    }

    /** @param array<string, mixed> $values */
    private function set(string $workspaceId, array $values): void
    {
        if (DB::table('workspaces')->where('id', $workspaceId)->update($values) !== 1) {
            throw new InvalidArgumentException('No such workspace.');
        }
        WorkspaceStatus::forget($workspaceId);
        DB::afterCommit(fn () => WorkspaceStatus::forget($workspaceId));
    }
}
