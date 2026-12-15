<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Confirmation\Application\ConfirmationEngine;

/** The customer wrote while the ladder waited (#194): stop reminding, a person takes it. Unique per run. */
final class CustomerAnswered implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $runId) {}

    public function uniqueId(): string
    {
        return 'confirmation-answered:'.$this->runId;
    }

    public function handle(ConfirmationEngine $engine): void
    {
        $engine->customerAnswered($this->runId);
    }
}
