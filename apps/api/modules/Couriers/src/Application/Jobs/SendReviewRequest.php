<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Couriers\Application\CustomerUpdates;

/** Asks a customer to rate their delivered order (#114), queued by couriers:tick. */
final class SendReviewRequest implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $uniqueFor = 600;

    public function __construct(public readonly string $messageId) {}

    public function uniqueId(): string
    {
        return $this->messageId;
    }

    public function handle(CustomerUpdates $updates): void
    {
        $updates->sendReview($this->messageId);
    }
}
