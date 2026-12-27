<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use Laravel\Octane\Events\RequestReceived;
use RuntimeException;

/**
 * Every request starts without a workspace (config/octane.php), whatever the one before it left in this worker. run() already sees to that, so this
 * finds nothing and asks the database nothing; if it ever does find one, that is reported. Jobs start the same way in QueueTenancy, and a command has a process of its own.
 */
final class StartWithoutWorkspace
{
    public function handle(RequestReceived $event): void
    {
        $context = $event->sandbox->make(TenantContext::class);
        if (! $context->isActive()) {
            return;
        }
        report(new RuntimeException('The request before left its workspace active.'));
        rescue($context->forget(...)); // none is active in PHP, also when the database can't be told
    }
}
