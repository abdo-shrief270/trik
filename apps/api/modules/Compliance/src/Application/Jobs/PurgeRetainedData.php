<?php

declare(strict_types=1);

namespace Modules\Compliance\Application\Jobs;

use App\Support\Features\Features;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Modules\Compliance\Application\Retention;

/**
 * One bounded retention purge (#294) for one workspace, queued inside it (it carries the workspace, and runs on its
 * shard). Unique per workspace while queued, so a slow day never stacks runs; what is left goes the next day.
 */
final class PurgeRetainedData implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $workspaceId) {}

    public function uniqueId(): string
    {
        return $this->workspaceId;
    }

    public function handle(Retention $retention): void
    {
        if (! Features::enabled('retention', $this->workspaceId)) {
            return;
        }
        $result = $retention->purge();
        if (array_sum($result) > 0) {
            Log::info('compliance.retention_purged', ['workspace_id' => $this->workspaceId, 'rows' => $result]);
        }
    }
}
