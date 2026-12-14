<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Tenancy\TenantContext;
use Modules\Orders\Application\Events\OrderChanged;
use Throwable;

/**
 * Counts a new order on the meter as soon as it enters Trik (after its commit, in its workspace). Never fails the
 * intake: a miss is reported and the cycle's reconcile counts the order before its period is billed.
 */
final class UsageListener
{
    public function __construct(private readonly UsageMeter $meter, private readonly TenantContext $tenant) {}

    public function orderChanged(OrderChanged $event): void
    {
        if ($event->change !== 'created') {
            return;
        }
        try {
            $this->tenant->run($event->workspaceId, fn () => $this->meter->record($event->orderId));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
