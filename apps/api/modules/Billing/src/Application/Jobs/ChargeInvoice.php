<?php

declare(strict_types=1);

namespace Modules\Billing\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Billing\Application\Payments;

/**
 * Charges an open invoice to the workspace's saved method (#149), in its workspace (QueueTenancy). Unique per invoice
 * while queued; one try: a failed charge is a payment outcome (dunning retries it), never a job retry that could
 * charge twice.
 */
final class ChargeInvoice implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public readonly string $invoiceId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->invoiceId;
    }

    public function handle(Payments $payments): void
    {
        $payments->chargeSaved($this->invoiceId);
    }
}
