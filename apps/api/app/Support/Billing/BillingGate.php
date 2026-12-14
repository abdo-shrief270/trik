<?php

declare(strict_types=1);

namespace App\Support\Billing;

/**
 * What billing allows a workspace (implemented by the Billing module, so other modules don't depend on it). A limited
 * workspace keeps receiving and confirming orders; it can't start new campaigns and sees a banner (#150, #149).
 */
interface BillingGate
{
    /** null: full access; else why the workspace is limited (`trial_ended`, `payment_overdue`, `cancelled`). */
    public function restriction(string $workspaceId): ?string;
}
