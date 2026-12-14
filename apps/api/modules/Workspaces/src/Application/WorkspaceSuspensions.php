<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Sharding\ShardMirror;
use App\Support\Sharding\Shards;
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
    public function __construct(private readonly Shards $shards, private readonly ShardMirror $mirror) {}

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
        $row = DB::connection($this->shards->catalog())->table('workspaces')->where('id', $workspaceId)->first(['suspended_at', 'suspended_reason']);
        if ($row === null) {
            throw new InvalidArgumentException('No such workspace.');
        }

        return [
            'suspended_at' => $row->suspended_at !== null ? Carbon::parse((string) $row->suspended_at)->toIso8601String() : null,
            'suspended_reason' => $row->suspended_reason !== null ? (string) $row->suspended_reason : null,
        ];
    }

    /**
     * In a catalog transaction of its own (nested when the caller has one), so a cache that can't be bumped rolls the
     * change back instead of leaving a committed suspension the cache contradicts. The bump comes before the shard copy:
     * a failed bump must not leave the shard's copy changed (its jobs read suspended_at there) while the catalog rolls back.
     *
     * @param  array<string, mixed>  $values
     */
    private function set(string $workspaceId, array $values): void
    {
        $catalog = DB::connection($this->shards->catalog());
        $catalog->transaction(function () use ($catalog, $workspaceId, $values): void {
            if ($catalog->table('workspaces')->where('id', $workspaceId)->update($values) !== 1) {
                throw new InvalidArgumentException('No such workspace.');
            }
            WorkspaceStatus::invalidate($workspaceId); // now (Redis down: the change rolls back) and again once committed
            $this->mirror->workspace($workspaceId); // the shard's jobs read suspended_at there (ADR 0015)
        });
    }
}
