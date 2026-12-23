<?php

declare(strict_types=1);

namespace App\Support\Orders;

/**
 * Where each order is on the confirmation ladder (#194), for the board's rows. Read inside the active workspace.
 * Implemented by the Confirmation module (it depends on Orders, so Orders asks through here).
 */
interface ConfirmationLadders
{
    /**
     * @param  list<string>  $orderIds
     * @return array<string, array{step: string, status: string, reason: string|null, messages_sent: int, reminders_sent: int, max_reminders: int, next_at: string|null}> order id => ladder; orders never asked are left out
     */
    public function forOrders(array $orderIds): array;
}
