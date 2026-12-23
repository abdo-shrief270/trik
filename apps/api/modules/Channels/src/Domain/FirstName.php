<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/**
 * The part of a teammate's name a website visitor may see: the first name, never the family name. Compound Arabic
 * first names keep both words (عبد الرحمن, Abdel Rahman, أبو بكر).
 */
final class FirstName
{
    private const array PREFIXES = ['عبد', 'أبو', 'ابو', 'abd', 'abdel', 'abdul', 'abu', 'abou'];

    public static function of(string $name): ?string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // an account named by its email shows nothing: that would hand the address to every visitor
        if ($words === [] || str_contains($words[0], '@')) {
            return null;
        }
        $first = in_array(mb_strtolower($words[0]), self::PREFIXES, true) && isset($words[1]) ? $words[0].' '.$words[1] : $words[0];

        return mb_substr($first, 0, 40);
    }
}
