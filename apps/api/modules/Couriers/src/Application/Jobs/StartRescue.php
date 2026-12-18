<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\FailOnException;
use Modules\Couriers\Application\Rescues;

/** A failed attempt (#196): the delivery rescue for that attempt, queued after the tracking commits. */
final class StartRescue implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $shipmentId, public readonly int $attempt) {}

    /** @return list<object> a credential no key reads fails the job once, never a retry loop */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(Rescues $rescues): void
    {
        $rescues->start($this->shipmentId, $this->attempt);
    }
}
