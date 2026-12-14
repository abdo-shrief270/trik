<?php

declare(strict_types=1);

namespace Modules\Orders\Domain;

/**
 * Where a shipped order is, as every courier's statuses are normalised to (#113, the Couriers contract; Shopify's
 * fulfilment statuses too). It only moves forward, except between a failed attempt and the next delivery round.
 */
enum DeliveryStatus: string
{
    case PickedUp = 'picked_up';
    case InTransit = 'in_transit';
    case OutForDelivery = 'out_for_delivery';
    case FailedAttempt = 'failed_attempt';
    case Delivered = 'delivered';
    case Returned = 'returned';

    public function rank(): int
    {
        return match ($this) {
            self::PickedUp => 1,
            self::InTransit => 2,
            self::OutForDelivery, self::FailedAttempt => 3,
            self::Delivered => 4,
            self::Returned => 5,
        };
    }

    /** May an order at $current move to this status? Late or repeated updates never move it back. */
    public function follows(?self $current): bool
    {
        if ($current === null) {
            return true;
        }
        if ($current === $this) {
            return false;
        }

        // another round: out for delivery → failed attempt → out for delivery again
        return $this->rank() > $current->rank() || ($this->rank() === 3 && $current->rank() === 3);
    }

    /** The order status this delivery status implies. */
    public function orderStatus(): OrderStatus
    {
        return match ($this) {
            self::Delivered => OrderStatus::Delivered,
            self::Returned => OrderStatus::Returned,
            default => OrderStatus::Shipped,
        };
    }

    /** The delivery status an order status implies when no courier said more (a person or a store moved it). */
    public static function fromOrderStatus(OrderStatus $status): ?self
    {
        return match ($status) {
            OrderStatus::Shipped => self::PickedUp,
            OrderStatus::Delivered => self::Delivered,
            OrderStatus::Returned => self::Returned,
            default => null,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}
