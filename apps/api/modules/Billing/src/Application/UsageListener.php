<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Tenancy\TenantContext;
use Modules\Orders\Application\Events\OrderChanged;
use Throwable;

/**
 * Counts a new order on the meter as soon as it enters Trik (after its commit, in its workspace). Never fails the
 * intake: a miss is reported and the cycle's reconcile counts the order before its period is billed. After the
 * confirmation engine has looked at the order, marks one it didn't send (afterConfirmationStart).
 */
final class UsageListener
{
    public function __construct(private readonly UsageMeter $meter, private readonly TenantContext $tenant, private readonly AccessCache $access) {}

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

    /**
     * Runs after every module's OrderChanged listeners (registered once the app has booted), so after the confirmation
     * engine's: a new order its gate didn't decide was not sent for confirmation, and is marked so the cap counts it
     * (#147 polish; AccessCache::confirmationNotSent, nothing with allow). Never fails the intake.
     */
    public function afterConfirmationStart(OrderChanged $event): void
    {
        if ($event->change !== 'created') {
            return;
        }
        try {
            $this->access->confirmationNotSent($event->workspaceId, $event->orderId);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
