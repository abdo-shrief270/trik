<?php

declare(strict_types=1);

namespace Modules\Team\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Team\Application\Assigner;

/** Runs the automatic assignment for one conversation (it was moved to a team's queue unassigned). */
final class AssignConversation implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $conversationId, public readonly string $reason) {}

    public function handle(Assigner $assigner): void
    {
        $assigner->assign($this->conversationId, $this->reason);
    }
}
