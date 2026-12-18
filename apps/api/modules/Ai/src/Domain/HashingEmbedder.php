<?php

declare(strict_types=1);

namespace Modules\Ai\Domain;

/**
 * A local, deterministic embedding (no external call): hashed word and character-trigram features of the normalised
 * text (TextNormaliser), signed, in DIMENSIONS buckets, scaled to unit length. Lexical rather than semantic, but it
 * matches Arabic spelling variants and Arabizi fragments, costs nothing and works offline: the default until a
 * provider with an embeddings API is configured. The model name carries the version: chunks of another model are
 * never compared with it.
 */
final class HashingEmbedder
{
    public const string MODEL = 'trik-hash-v1';

    public const int DIMENSIONS = 256;

    /** @return list<float> */
    public static function embed(string $text): array
    {
        /** @var array<int, float> $v */
        $v = array_fill(0, self::DIMENSIONS, 0.0);
        $words = TextNormaliser::words($text);
        foreach ($words as $word) {
            self::add($v, 'w:'.$word, 2.0);
            $padded = ' '.$word.' ';
            $len = mb_strlen($padded);
            for ($i = 0; $i + 3 <= $len; $i++) {
                self::add($v, 't:'.mb_substr($padded, $i, 3), 1.0);
            }
        }
        $norm = sqrt(array_sum(array_map(fn (float $x): float => $x * $x, $v)));
        if ($norm == 0.0) {
            return array_values($v);
        }

        return array_values(array_map(fn (float $x): float => round($x / $norm, 6), $v));
    }

    /** @param array<int, float> $v */
    private static function add(array &$v, string $feature, float $weight): void
    {
        $h = crc32($feature);
        $v[$h % self::DIMENSIONS] += ($h & 0x80000000) !== 0 ? -$weight : $weight;
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function similarity(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $i => $x) {
            $sum += $x * ($b[$i] ?? 0.0);
        }

        return $sum;
    }
}
