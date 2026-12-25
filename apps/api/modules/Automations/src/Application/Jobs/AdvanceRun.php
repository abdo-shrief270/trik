<?php

declare(strict_types=1);

namespace Modules\Automations\Application\Jobs;

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\Turns;
use App\Support\Queue\WaitsItsTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Automations\Application\RunEngine;
use Throwable;

/**
 * Takes a run's next steps (inside its workspace, QueueTenancy). Unique per run while queued; once it runs, a second
 * job for the same run waits on the run's row lock and finds the steps already taken. Started by a customer's message, it
 * runs before what their next message sets off (Turns); woken by the tick, it keeps no order.
 */
final class AdvanceRun implements InOrder, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 300];

    public int $uniqueFor = 600;

    public function __construct(public readonly string $runId) {}

    public function uniqueId(): string
    {
        return $this->runId;
    }

    public function turn(): ?Turn
    {
        return app(Turns::class)->behindCurrent();
    }

    public function handle(RunEngine $engine): void
    {
        $engine->advance($this->runId);
    }

    /** Tries spent: the run fails rather than being woken by the tick forever. */
    public function failed(?Throwable $e = null): void
    {
        app(RunEngine::class)->giveUp($this->runId);
    }
}
