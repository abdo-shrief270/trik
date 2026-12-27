<?php

declare(strict_types=1);

namespace App\Support\Http;

use Closure;

/**
 * A filter that takes several values in one query parameter, comma-separated (`channel=whatsapp,messenger`): any of them
 * matches. One value is the same as before the filter took several.
 */
final class CommaList
{
    /** The most values one filter takes, unless it says otherwise: more is a script, not somebody ticking boxes. */
    public const int MAX = 20;

    /**
     * Validation rules: every value passes $valid, at most $max of them, none empty (`a,,b`).
     *
     * @param  Closure(string): bool  $valid
     * @param  string  $use  what the filter takes, for the error: 'a tag id'
     * @return list<string|Closure>
     */
    public static function rules(Closure $valid, string $use, int $max = self::MAX): array
    {
        return ['sometimes', 'string', 'max:'.($max * 40), function (string $attribute, mixed $value, Closure $fail) use ($valid, $use, $max): void {
            $values = is_string($value) ? explode(',', $value) : [];
            if (count($values) > $max) {
                $fail($max === 1 ? "Use one value: {$use}." : "Use at most {$max} values.");
            } elseif ($values === [] || array_filter($values, fn (string $v): bool => ! $valid($v)) !== []) {
                $fail($max === 1 ? "Use {$use}." : "Use {$use}, or several separated by commas.");
            }
        }];
    }

    /**
     * The values of a validated filter, each once.
     *
     * @return list<string>
     */
    public static function values(mixed $value): array
    {
        return is_string($value) ? array_values(array_unique(array_filter(explode(',', $value), fn (string $v): bool => $v !== ''))) : [];
    }
}
