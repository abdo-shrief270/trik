<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/**
 * A product costs spreadsheet (#221): a header row with the SKU and the cost, and optionally the day the cost takes
 * effect and its currency (English or Arabic names). Without a date, the cost takes effect on `$today`; without a
 * currency, the workspace's. A later row for the same SKU and day replaces an earlier one.
 */
final class ProductCostCsv
{
    public const int MAX_ERRORS = 100;

    private const array COLUMNS = [
        'sku' => '/^(sku|item[ _]?code|product[ _]?code|variant[ _]?sku|كود|الكود|كود المنتج|رمز المنتج|sku المنتج)$/u',
        'cost' => '/^(cost|unit[ _]?cost|cost[ _]?price|cogs|التكلفة|تكلفة|سعر التكلفة|تكلفة الوحدة)$/u',
        'effective_from' => '/^(effective[ _]?from|from|date|start|starts|من|من تاريخ|التاريخ|تاريخ البدء)$/u',
        'currency' => '/^(currency|العملة|عملة)$/u',
    ];

    /**
     * @param  list<array{line: int, cells: list<string>}>  $rows
     * @return array{costs: list<array{sku: string, cost: int, currency: string, effective_from: string}>, rows: int, rejected: int, errors: list<array{line: int, column: string|null, reason: string}>}
     */
    public static function parse(array $rows, string $currency, string $today): array
    {
        $errors = [];
        $error = function (int $line, ?string $column, string $reason) use (&$errors): void {
            if (count($errors) < self::MAX_ERRORS) {
                $errors[] = ['line' => $line, 'column' => $column, 'reason' => $reason];
            }
        };
        if ($rows === []) {
            return ['costs' => [], 'rows' => 0, 'rejected' => 0, 'errors' => []];
        }
        $map = CsvTable::columns(array_shift($rows)['cells'], self::COLUMNS);
        if (! isset($map['sku'], $map['cost'])) {
            return ['costs' => [], 'rows' => count($rows), 'rejected' => count($rows), 'errors' => [['line' => 1, 'column' => null, 'reason' => 'missing_columns']]];
        }

        $costs = [];
        $rejected = 0;
        foreach ($rows as $row) {
            $cell = fn (string $f): string => isset($map[$f]) ? ($row['cells'][$map[$f]] ?? '') : '';
            $sku = $cell('sku');
            $cur = $cell('currency') === '' ? $currency : strtoupper($cell('currency'));
            $day = $cell('effective_from') === '' ? $today : CsvTable::date($cell('effective_from'));
            $reason = match (true) {
                $sku === '' || mb_strlen($sku) > 100 => ['sku', 'invalid_sku'],
                ! Currency::valid($cur) => ['currency', 'invalid_currency'],
                $day === null => ['effective_from', 'invalid_date'],
                Currency::parse($cell('cost'), $cur) === null => ['cost', 'invalid_amount'],
                default => null,
            };
            if ($reason !== null) {
                $rejected++;
                $error($row['line'], $reason[0], $reason[1]);

                continue;
            }
            if ($day === null) {
                continue; // unreachable: invalid_date above
            }
            $costs[$sku."\0".$day] = ['sku' => $sku, 'cost' => (int) Currency::parse($cell('cost'), $cur), 'currency' => $cur, 'effective_from' => $day];
        }

        return ['costs' => array_values($costs), 'rows' => count($rows), 'rejected' => $rejected, 'errors' => $errors];
    }
}
