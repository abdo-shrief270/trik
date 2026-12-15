<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Sheets;

use Modules\Orders\Domain\OrderStatus;

/**
 * Order statuses as a sheet shows them: written in the sheet's language, read in Arabic, English or as the code
 * (case, spaces, dashes and Arabic letter variants don't matter).
 */
final class SheetStatus
{
    /** @var array<string, array{ar: string, en: string}> */
    private const LABELS = [
        'new' => ['ar' => 'جديد', 'en' => 'New'],
        'confirming' => ['ar' => 'جاري التأكيد', 'en' => 'Confirming'],
        'awaiting_deposit' => ['ar' => 'في انتظار العربون', 'en' => 'Awaiting deposit'],
        'confirmed' => ['ar' => 'مؤكد', 'en' => 'Confirmed'],
        'ready_to_ship' => ['ar' => 'جاهز للشحن', 'en' => 'Ready to ship'],
        'shipped' => ['ar' => 'تم الشحن', 'en' => 'Shipped'],
        'delivered' => ['ar' => 'تم التسليم', 'en' => 'Delivered'],
        'returned' => ['ar' => 'مرتجع', 'en' => 'Returned'],
        'cancelled' => ['ar' => 'ملغي', 'en' => 'Cancelled'],
    ];

    /** More words people type. */
    private const ALIASES = [
        'canceled' => 'cancelled', 'ملغى' => 'cancelled', 'اتلغى' => 'cancelled', 'الغاء' => 'cancelled', 'تم الالغاء' => 'cancelled',
        'مؤكده' => 'confirmed', 'اتأكد' => 'confirmed', 'تم التأكيد' => 'confirmed', 'تم التاكيد' => 'confirmed',
        'شحن' => 'shipped', 'اتشحن' => 'shipped', 'اتسلم' => 'delivered', 'تم الاستلام' => 'delivered', 'مرتجعه' => 'returned', 'رجع' => 'returned',
    ];

    public static function label(OrderStatus $status, string $language): string
    {
        return self::LABELS[$status->value][$language === 'en' ? 'en' : 'ar'];
    }

    /** The status a cell names, or null (empty or unknown). */
    public static function parse(string $cell): ?OrderStatus
    {
        $key = self::normalise($cell);
        if ($key === '') {
            return null;
        }
        foreach (self::LABELS as $code => $labels) {
            if ($key === self::normalise($code) || $key === self::normalise($labels['ar']) || $key === self::normalise($labels['en'])) {
                return OrderStatus::from($code);
            }
        }
        foreach (self::ALIASES as $alias => $code) {
            if ($key === self::normalise($alias)) {
                return OrderStatus::from($code);
            }
        }

        return null;
    }

    private static function normalise(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = str_replace(['أ', 'إ', 'آ', 'ة', 'ى', '_', '-'], ['ا', 'ا', 'ا', 'ه', 'ي', ' ', ' '], $s);

        return (string) preg_replace('/\s+/u', ' ', $s);
    }
}
