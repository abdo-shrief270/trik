<?php

declare(strict_types=1);

namespace Modules\Orders\Domain;

/** How an order is paid, as the orders list filters it: on delivery, online, or a paid deposit and the rest on delivery. */
enum PaymentKind: string
{
    case Cod = 'cod';
    case Prepaid = 'prepaid';
    case Deposit = 'deposit';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $k): string => $k->value, self::cases());
    }
}
