<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

/** A customer's value tier (#74), from their delivered orders with this seller. */
enum ValueTier: string
{
    case New = 'new';
    case Regular = 'regular';
    case Vip = 'vip';

    public static function of(int $delivered, int $deliveredValue, int $regularOrders, int $vipOrders, int $vipValue): self
    {
        return match (true) {
            $delivered >= max(1, $vipOrders) || ($vipValue > 0 && $deliveredValue >= $vipValue && $delivered > 0) => self::Vip,
            $delivered >= max(1, $regularOrders) => self::Regular,
            default => self::New,
        };
    }
}
