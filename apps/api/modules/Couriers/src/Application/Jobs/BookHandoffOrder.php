<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\FailOnException;
use Modules\Couriers\Application\Handoffs;

/** One order of a bulk handoff (#195), booked with its courier; the handoff keeps the result. */
final class BookHandoffOrder implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $handoffId, public readonly string $orderId) {}

    /** @return list<object> a credential no key reads fails the job once, never a retry loop */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(Handoffs $handoffs): void
    {
        $handoffs->bookOne($this->handoffId, $this->orderId);
    }
}
