<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/**
 * Splits an integer amount into parts that add up to it exactly (no money lost to rounding): evenly, or in proportion
 * to weights (largest remainder; ties go to the earlier part, so the result is the same on every run).
 */
final class Split
{
    /** @return list<int> */
    public static function even(int $amount, int $parts): array
    {
        if ($parts <= 0) {
            return [];
        }
        $base = intdiv($amount, $parts);
        $rest = $amount - $base * $parts;
        $out = array_values(array_fill(0, $parts, $base));
        $step = $rest >= 0 ? 1 : -1;
        for ($i = 0; $i < abs($rest); $i++) {
            $out[$i] += $step;
        }

        return array_values($out);
    }

    /**
     * @param  list<int>  $weights  non-negative; all zero splits evenly
     * @return list<int>
     */
    public static function weighted(int $amount, array $weights): array
    {
        $n = count($weights);
        $sum = array_sum($weights);
        if ($n === 0) {
            return [];
        }
        if ($amount < 0) {
            return array_map(fn (int $v): int => -$v, self::weighted(-$amount, $weights));
        }
        if ($sum <= 0) {
            return self::even($amount, $n);
        }
        $out = [];
        $remainders = [];
        $given = 0;
        foreach ($weights as $i => $w) {
            $exact = $amount * ($w / $sum);
            $part = (int) floor($exact);
            $out[$i] = $part;
            $remainders[$i] = $exact - $part;
            $given += $part;
        }
        $rest = $amount - $given;
        // largest remainders first; equal remainders keep their order (stable sort)
        $order = array_keys($remainders);
        usort($order, fn (int $a, int $b): int => $remainders[$b] <=> $remainders[$a] ?: $a <=> $b);
        for ($i = 0; $i < $rest; $i++) {
            $out[$order[$i % $n]]++;
        }

        return array_values($out);
    }
}
