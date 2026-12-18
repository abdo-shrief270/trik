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

    /**
     * The daily broadcast limit of the workspace's plan: the terms its subscription took when the term began (a trial
     * counts as its plan). A cancelled or expired subscription keeps the lower of its last terms' limit and the default
     * (`trik.limits.broadcast_daily_cap.default`), for the campaigns already scheduled or sending in parts. Null where
     * billing is off for the workspace or there is no subscription yet: the default applies then.
     *
     * @return array{plan: string, limit: int}|null
     */
    public function planBroadcastLimit(string $workspaceId): ?array;

    /**
     * How many WhatsApp numbers the workspace's plan includes (#267, #554), read like planBroadcastLimit(): null where
     * billing is off for the workspace or no subscription is running (no plan limit then).
     *
     * @return array{plan: string, limit: int}|null
     */
    public function planNumbers(string $workspaceId): ?array;

    /**
     * Whether a new order's confirmation must not start because the workspace has used its plan's bundle and its
     * overage setting is "block", or "cap at N" and N extra orders are used (#147). Only for a paid term (active or
     * past due) where billing is on: the trial and the allow setting never block. $orderId is not counted itself.
     */
    public function confirmationBlocked(string $workspaceId, string $orderId): bool;
}
