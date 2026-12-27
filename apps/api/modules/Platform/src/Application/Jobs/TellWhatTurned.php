<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Jobs;

use App\Support\Realtime\Live;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * The moment an announcement or a feature begins or ends by itself: nobody writes anything then, so the open screens are told
 * by this job (Turning queues it for that second). Not of one workspace: it names those it tells.
 */
final class TellWhatTurned implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 2;

    /** @param list<string>|null $workspaceIds null: everyone */
    public function __construct(public readonly string $area, public readonly ?array $workspaceIds = null) {}

    public function handle(): void
    {
        if ($this->workspaceIds === null) {
            Live::everyone($this->area);
        }
        foreach ($this->workspaceIds ?? [] as $id) {
            Live::changed($id, $this->area);
        }
    }
}
