<?php

declare(strict_types=1);

namespace Modules\Team\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Team\Application\Assigner;

/**
 * The backlog sweep (#544) right away, when someone may have room for the conversations already waiting unassigned: an
 * agent came online (by hand, by an owner, or back from auto-away with a heartbeat), or an owner changed someone's
 * capacity or shift, or the workspace's default capacity (owner decision 2026-12-18). Queued after the change commits,
 * inside its workspace (QueueTenancy), at most one waiting per workspace (unique); `team:tick` still sweeps every
 * minute for what frees up otherwise (a conversation closed, a shift starting). Assigner::sweep() does the rest: only
 * where a rule assigns, by teams, capacity, shifts and status, under the workspace's assignment lock, one bounded batch.
 */
final class SweepBacklog implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** Conversations assigned per sweep (as `team:tick`'s). */
    public const int BATCH = 100;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    /** A second change within this many seconds rides on the sweep already queued. */
    public int $uniqueFor = 30;

    public function __construct(public readonly string $workspaceId) {}

    public function uniqueId(): string
    {
        return $this->workspaceId;
    }

    public function handle(Assigner $assigner): void
    {
        $assigner->sweep(self::BATCH);
    }
}
