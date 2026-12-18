<?php

declare(strict_types=1);

namespace Modules\Couriers\Domain;

/**
 * A return or exchange (#197):
 * requested → approved | rejected; approved → pickup_booked → picked_up → received (the courier's tracking, or a
 * person); approved → received (the customer brought it back); received → refunded | exchanged | closed;
 * requested / approved → cancelled.
 */
enum ReturnStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case PickupBooked = 'pickup_booked';
    case PickedUp = 'picked_up';
    case Received = 'received';
    case Refunded = 'refunded';
    case Exchanged = 'exchanged';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public function next(): array
    {
        return match ($this) {
            self::Requested => [self::Approved, self::Rejected, self::Cancelled],
            self::Approved => [self::PickupBooked, self::Received, self::Cancelled],
            self::PickupBooked => [self::PickedUp, self::Received],
            self::PickedUp => [self::Received],
            self::Received => [self::Refunded, self::Exchanged, self::Closed],
            self::Rejected, self::Refunded, self::Exchanged, self::Closed, self::Cancelled => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    public function isOpen(): bool
    {
        return $this->next() !== [];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}
