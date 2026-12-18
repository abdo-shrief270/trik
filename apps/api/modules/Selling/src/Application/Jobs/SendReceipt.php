<?php

declare(strict_types=1);

namespace Modules\Selling\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Selling\Application\Receipts;

/** The receipt of an order placed in chat (#217), after its commit, inside its workspace (QueueTenancy). */
final class SendReceipt implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $orderId) {}

    public function handle(Receipts $receipts): void
    {
        $receipts->send($this->orderId, null, false);
    }
}
