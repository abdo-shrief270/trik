<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WriteBack;

use Modules\Orders\Application\ItemsEdit;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Workspaces\Application\WorkspaceLocale;

/** What Trik writes in a store's order note where the store has no field for it: for the seller's own team, in Arabic. */
final class StoreNotes
{
    /** How the line in a shared note is found again (Shopify has one note per order). */
    public const string PAID = 'تريك: العميل دفع مقدم';

    public static function payment(OrderSnapshot $o): string
    {
        return self::PAID.' '.WorkspaceLocale::money($o->amountPaid, $o->currency).'. المطلوب تحصيله عند الاستلام: '.WorkspaceLocale::money($o->codAmount, $o->currency).'.';
    }

    public static function items(ItemsEdit $edit, OrderSnapshot $o): string
    {
        $lines = array_map(fn (array $l): string => $l['quantity'].' × '.$l['title'].($l['variant'] === null ? '' : ' ('.$l['variant'].')'), $edit->lines);

        return mb_substr('تريك: الطلب اتغير باتفاق مع العميل. المنتجات دلوقتي: '.implode('، ', $lines), 0, 1500)
            .'. الإجمالي: '.WorkspaceLocale::money($o->total, $o->currency).'، والمطلوب تحصيله عند الاستلام: '.WorkspaceLocale::money($o->codAmount, $o->currency).'.';
    }
}
