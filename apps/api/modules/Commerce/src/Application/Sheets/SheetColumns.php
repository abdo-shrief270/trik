<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Sheets;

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
