<?php

declare(strict_types=1);

namespace Modules\Automations\Domain;

/**
 * Variables in texts, template parameters, notes and field values: {{contact.name}}, {{order.number}}… Filled from the
 * run's facts when the step runs; a variable without a value becomes empty (a template parameter can't be empty: the
 * step then fails with `missing-variable`). Phones are never a variable.
 */
final class Placeholders
{
    public const array ALLOWED = [
        'contact.name', 'contact.first_name',
        'order.number', 'order.total', 'order.status', 'order.tracking_url', 'order.tracking_page', 'order.tracking_number', 'order.courier',
        'cart.url', 'cart.total',
        'keyword',
    ];

    private const string PATTERN = '/\{\{\s*([a-z_.]+)\s*\}\}/';

    /** @return list<string> the unknown variables of a text */
    public static function unknown(string $text): array
    {
        preg_match_all(self::PATTERN, $text, $m);

        return array_values(array_unique(array_diff($m[1], self::ALLOWED)));
    }

    /**
     * @param  array<string, string|null>  $values  by variable
     * @param  list<string>  $missing  filled with the variables that had no value
     */
    public static function fill(string $text, array $values, array &$missing = []): string
    {
        return (string) preg_replace_callback(self::PATTERN, function (array $m) use ($values, &$missing): string {
            $value = $values[$m[1]] ?? null;
            if ($value === null || $value === '') {
                $missing[] = $m[1];

                return '';
            }

            return $value;
        }, $text);
    }
}
