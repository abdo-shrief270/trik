<?php

declare(strict_types=1);

namespace Modules\Orders\Domain;

/**
 * Compares an order's lines in Trik with a store's (#116). The two write the same thing slightly differently ("L/أزرق",
 * "L / أزرق", "Size: L"), and a line a person typed has no store id: the same variant, and the same SKU when both have one,
 * else the same title. An SKU alone is not enough: some platforms give every size the product's SKU.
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
        $skuA = self::norm($a['sku']);
        $skuB = self::norm($b['sku']);
        if ($skuA !== '' && $skuB !== '') {
            return $skuA === $skuB && self::sameVariant($a['variant'], $b['variant']);
        }

        // no SKU to go by: the title, and exactly the same variant
        return self::norm($a['title']) === self::norm($b['title']) && self::norm(implode('', self::words($a['variant']))) === self::norm(implode('', self::words($b['variant'])));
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

    /**
     * Two texts of one variant under the same SKU: all the words of the shorter are in the longer ("L" and "Size: L"; never
     * "L" and "XL"). One with a variant and one without are not the same.
     */
    public static function sameVariant(?string $a, ?string $b): bool
    {
        [$a, $b] = [self::words($a), self::words($b)];
        if (count($a) > count($b)) {
            [$a, $b] = [$b, $a];
        }

        return $a === [] ? $b === [] : array_diff($a, $b) === [];
    }

    /** @return list<string> */
    private static function words(?string $s): array
    {
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $s)) ?: [], fn (string $w): bool => $w !== ''));

        return $words === ['default', 'title'] ? [] : $words; // what Shopify calls the only variant of a product
    }

    private static function norm(?string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $s));
    }
}
