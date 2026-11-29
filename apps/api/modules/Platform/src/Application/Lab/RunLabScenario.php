<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Platform\Infrastructure\Models\LabRun;

/**
 * Sends one run's delivery to the intake, from a worker (never inside the admin request), and records the answer.
 * Only the run id is queued: the secrets are read from the environment when sending.
 */
final class RunLabScenario implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $runId)
    {
        $this->onQueue((string) config('trik.lab.queue', 'default'));
    }

    public function handle(LabSender $sender): void
    {
        $run = LabRun::query()->find($this->runId);
        if ($run !== null) {
            $sender->send($run);
        }
    }
}
