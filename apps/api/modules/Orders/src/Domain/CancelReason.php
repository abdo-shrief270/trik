<?php

declare(strict_types=1);

namespace Modules\Orders\Domain;

/**
 * Why an order was cancelled (#142), so the confirmation report can group them. `customer_cancelled` is set by the
 * confirmation engine when the customer taps Cancel on WhatsApp; the rest are an agent's choice. A free-text note can
 * go with any of them.
 */
enum CancelReason: string
{
    case CustomerCancelled = 'customer_cancelled';
    case Unreachable = 'unreachable';
    case WrongAddress = 'wrong_address';
    case ChangedMind = 'changed_mind';
    case Duplicate = 'duplicate';
    case Fake = 'fake';
    case OutOfStock = 'out_of_stock';
    case Price = 'price';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
