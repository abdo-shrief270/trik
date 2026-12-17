<?php

declare(strict_types=1);

namespace Modules\Automations\Domain;

/**
 * Matches a folded text against folded keywords (#131):
 *  - `exact`: the whole message is the keyword;
 *  - `word` (the default): the keyword appears as whole words ("سعر" matches "كام السعر؟" through the article only when
 *    written with it: "السعر"), so "price" never matches "priceless";
 *  - `contains`: anywhere, inside words too (Arabic attached prefixes: "بالسعر" contains "سعر").
 */
final class KeywordMatcher
{
    public const array MODES = ['exact', 'word', 'contains'];

    /** @param list<string> $keywords already folded */
    public static function matches(string $folded, array $keywords, string $mode): ?string
    {
        if ($folded === '') {
            return null;
        }
        foreach ($keywords as $keyword) {
            if ($keyword === '') {
                continue;
            }
            $hit = match ($mode) {
                'exact' => $folded === $keyword,
                'contains' => str_contains($folded, $keyword),
                default => str_contains(' '.$folded.' ', ' '.$keyword.' '),
            };
            if ($hit) {
                return $keyword;
            }
        }

        return null;
    }
}
