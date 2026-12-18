<?php

declare(strict_types=1);

namespace Modules\Couriers\Domain;

/** Why a customer returns or exchanges an order (#197). */
enum ReturnReason: string
{
    case Damaged = 'damaged';
    case WrongItem = 'wrong_item';
    case NotAsDescribed = 'not_as_described';
    case Size = 'size';
    case ChangedMind = 'changed_mind';
    case Late = 'late';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}
