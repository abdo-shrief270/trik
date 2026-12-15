<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Domain\OrderStatus;

/** The customer said yes on a call (#193): the order is confirmed, or asked for its deposit when its risk action wants one. */
final class ConfirmOrder
{
    public function __construct(private readonly ManageOrder $manage, private readonly DepositFlow $deposits) {}

    /** @return 'confirmed'|'deposit' */
    public function byCall(OrderSnapshot $order, string $actorId): string
    {
        if ($this->deposits->needed($order)) {
            $this->deposits->request($order, 'call', $actorId);

            return 'deposit';
        }
        $this->manage->moveById($order->id, OrderStatus::Confirmed, $actorId, 'call');

        return 'confirmed';
    }
}
