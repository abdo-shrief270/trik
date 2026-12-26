<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Sheets;

use Modules\Addresses\Domain\Currency;

/** Which column holds what in a seller's sheet (#120). order_number and status are required. */
final class SheetColumns
{
    public const FIELDS = ['order_number', 'placed_at', 'customer_name', 'phone', 'address', 'governorate', 'items', 'total', 'payment', 'status', 'tracking'];

    public const REQUIRED = ['order_number', 'status'];

    /** @var array<string, array{ar: string, en: string}> the header row Trik writes on an empty tab */
    public const TITLES = [
        'order_number' => ['ar' => 'رقم الطلب', 'en' => 'Order'],
        'placed_at' => ['ar' => 'التاريخ', 'en' => 'Date'],
        'customer_name' => ['ar' => 'اسم العميل', 'en' => 'Customer'],
        'phone' => ['ar' => 'الموبايل', 'en' => 'Phone'],
        'address' => ['ar' => 'العنوان', 'en' => 'Address'],
        'governorate' => ['ar' => 'المحافظة', 'en' => 'Governorate'],
        'items' => ['ar' => 'المنتجات', 'en' => 'Items'],
        'total' => ['ar' => 'الإجمالي', 'en' => 'Total'],
        'payment' => ['ar' => 'الدفع', 'en' => 'Payment'],
        'status' => ['ar' => 'الحالة', 'en' => 'Status'],
        'tracking' => ['ar' => 'رقم الشحنة', 'en' => 'Tracking'],
    ];

    /** What a change made in Trik with the customer touches, besides the status: these cells follow it. */
    public const AGREED = ['items', 'total', 'payment', 'address', 'governorate'];

    /**
     * Why this mapping can't be used, or null.
     *
     * @param  array<string, mixed>  $columns
     */
    public static function problem(array $columns): ?string
    {
        foreach (self::REQUIRED as $field) {
            if (! isset($columns[$field])) {
                return "The {$field} column is required.";
            }
        }
        $seen = [];
        foreach ($columns as $field => $letter) {
            if (! in_array($field, self::FIELDS, true)) {
                return "Unknown field {$field}.";
            }
            if (! is_string($letter) || preg_match('/^[A-Z]{1,2}$/', $letter) !== 1) {
                return "The {$field} column must be a column letter (A, B… AA).";
            }
            if (isset($seen[$letter])) {
                return "Column {$letter} is used twice.";
            }
            $seen[$letter] = true;
        }

        return null;
    }

    /**
     * The order's cells, all but the status.
     *
     * @param  array{number: string, placed_at: string, customer_name: string|null, customer_phone: string, address: string|null, governorate: string|null, items: string, total: int, currency: string, payment_method: string, tracking_number: string|null, amount_paid: int, cod_amount: int, ...}  $o  OrderReader's row
     * @param  'ar'|'en'  $language
     * @return array<string, string> field => text
     */
    public static function values(array $o, string $language): array
    {
        $money = fn (int $minor): string => Currency::plain($minor, $o['currency']).' '.$o['currency'];
        $payment = match (true) {
            $o['payment_method'] !== 'cod' => $language === 'en' ? 'Paid' : 'مدفوع',
            // part of it is paid: whoever ships from the sheet must see what is left to collect
            $o['amount_paid'] > 0 => $language === 'en' ? 'Collect '.$money($o['cod_amount']).' (paid '.$money($o['amount_paid']).')' : 'يتحصّل '.$money($o['cod_amount']).' (مدفوع '.$money($o['amount_paid']).')',
            default => $language === 'en' ? 'Cash on delivery' : 'الدفع عند الاستلام',
        };

        return [
            'order_number' => $o['number'], 'placed_at' => str_replace('T', ' ', substr($o['placed_at'], 0, 16)), 'customer_name' => (string) $o['customer_name'],
            'phone' => '+'.$o['customer_phone'], 'address' => (string) $o['address'], 'governorate' => (string) $o['governorate'],
            'items' => $o['items'], 'total' => $money($o['total']), 'payment' => $payment, 'tracking' => (string) $o['tracking_number'],
        ];
    }

    /**
     * One row of cells from column A to the last mapped column.
     *
     * @param  array<string, string>  $columns
     * @param  array<string, string>  $values  field => text
     * @return list<string>
     */
    public static function row(array $columns, array $values): array
    {
        $width = max([-1, ...array_values(array_map(fn (string $l): int => A1::index($l), $columns))]) + 1;
        $row = array_fill(0, $width, '');
        foreach ($columns as $field => $letter) {
            $row[A1::index($letter)] = $values[$field] ?? '';
        }

        return array_values($row);
    }
}
