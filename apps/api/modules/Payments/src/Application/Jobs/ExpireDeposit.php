<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Payments\Application\Deposits;

/** Queued by `payments:tick` inside the deposit's workspace; unique per deposit, so the minute tick never queues it twice. */
final class ExpireDeposit implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $depositId) {}

    public function uniqueId(): string
    {
        return 'deposit-expire:'.$this->depositId;
    }

    public function handle(Deposits $deposits): void
    {
        $deposits->expire($this->depositId);
    }
}
