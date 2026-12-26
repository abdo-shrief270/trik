<?php

declare(strict_types=1);

namespace Modules\Orders\Domain;

/**
 * Compares an order's lines in Trik with a store's (#116). The two write the same thing slightly differently ("L/أزرق",
 * "L / أزرق"), and a line a person typed has no store id: the same variant text, and the same SKU when both have one, else
 * the same title. An SKU alone is not enough: some platforms give every size the product's SKU.
 *
 * @phpstan-type Line array{title: string, variant: string|null, sku: string|null, quantity: int, ...}
 */
final class OrderLines
{
    /**
     * @param  Line  $a
     * @param  Line  $b
     */
    public static function match(array $a, array $b): bool
    {
        if (self::variant($a['variant']) !== self::variant($b['variant'])) {
            return false;
        }
        $skuA = self::norm($a['sku']);
        $skuB = self::norm($b['sku']);

        return $skuA !== '' && $skuB !== '' ? $skuA === $skuB : self::norm($a['title']) === self::norm($b['title']);
    }

    /**
     * The same goods in the same quantities, whatever the order and the split into lines.
     *
     * @param  list<Line>  $a
     * @param  list<Line>  $b
     */
    public static function same(array $a, array $b): bool
    {
        $left = array_map(fn (array $l): int => $l['quantity'], $b);
        foreach ($a as $line) {
            $need = $line['quantity'];
            foreach ($b as $i => $other) {
                if ($need === 0) {
                    break;
                }
                if ($left[$i] > 0 && self::match($line, $other)) {
                    $take = min($need, $left[$i]);
                    $left[$i] -= $take;
                    $need -= $take;
                }
            }
            if ($need > 0) {
                return false;
            }
        }

        return array_sum($left) === 0;
    }

    /** Shopify calls the only variant of a product "Default Title". */
    private static function variant(?string $s): string
    {
        $v = self::norm($s);

        return $v === 'defaulttitle' ? '' : $v;
    }

    private static function norm(?string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $s));
    }
}
