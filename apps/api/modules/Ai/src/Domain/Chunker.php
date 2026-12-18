<?php

declare(strict_types=1);

namespace Modules\Ai\Domain;

/**
 * Splits a document into pieces the agent can quote (#256): paragraphs packed up to MAX characters, a long paragraph cut
 * at sentence ends (or hard at MAX), each piece starting with the end of the previous one (OVERLAP) so an answer that
 * straddles two pieces is still found.
 */
final class Chunker
{
    public const int MAX = 900;

    public const int OVERLAP = 120;

    /** @return list<string> */
    public static function split(string $text, int $max = self::MAX): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $paragraphs = array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/u', $text) ?: []), fn (string $p): bool => $p !== ''));
        $pieces = [];
        foreach ($paragraphs as $p) {
            $p = (string) preg_replace('/\s+/u', ' ', $p);
            if (mb_strlen($p) <= $max) {
                $pieces[] = $p;

                continue;
            }
            $current = '';
            foreach (preg_split('/(?<=[.!?؟。\n])\s+/u', $p) ?: [] as $sentence) {
                while (mb_strlen($sentence) > $max) {
                    if ($current !== '') {
                        $pieces[] = $current;
                        $current = '';
                    }
                    $pieces[] = mb_substr($sentence, 0, $max);
                    $sentence = mb_substr($sentence, $max);
                }
                if ($current !== '' && mb_strlen($current) + 1 + mb_strlen($sentence) > $max) {
                    $pieces[] = $current;
                    $current = '';
                }
                $current = $current === '' ? $sentence : $current.' '.$sentence;
            }
            if (trim($current) !== '') {
                $pieces[] = $current;
            }
        }

        $chunks = [];
        $current = '';
        foreach ($pieces as $piece) {
            if ($current !== '' && mb_strlen($current) + 2 + mb_strlen($piece) > $max) {
                $chunks[] = $current;
                $tail = mb_substr($current, -self::OVERLAP);
                $current = mb_strlen($tail) + 2 + mb_strlen($piece) <= $max + self::OVERLAP ? $tail.' … '.$piece : $piece;

                continue;
            }
            $current = $current === '' ? $piece : $current."\n\n".$piece;
        }
        if (trim($current) !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }
}
