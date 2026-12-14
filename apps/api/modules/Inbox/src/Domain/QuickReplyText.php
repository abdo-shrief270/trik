<?php

declare(strict_types=1);

namespace Modules\Inbox\Domain;

/**
 * A quick reply's body with its variables filled in (#64): {{customer_name}}, {{order_number}}, {{order_total}},
 * {{tracking_link}} (spaces inside the braces allowed). A variable without a value becomes empty and is reported, so
 * the agent sees what to fill in; anything else in braces is left as it is.
 */
final class QuickReplyText
{
    public const array VARIABLES = ['customer_name', 'order_number', 'order_total', 'tracking_link'];

    /**
     * @param  array<string, string|null>  $values
     * @return array{text: string, missing: list<string>}
     */
    public static function render(string $body, array $values): array
    {
        $missing = [];
        $text = (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function (array $m) use ($values, &$missing): string {
            if (! in_array($m[1], self::VARIABLES, true)) {
                return $m[0];
            }
            $value = $values[$m[1]] ?? null;
            if ($value === null || $value === '') {
                $missing[] = $m[1];

                return '';
            }

            return $value;
        }, $body);

        return ['text' => trim((string) preg_replace('/[ \t]{2,}/u', ' ', $text)), 'missing' => array_values(array_unique($missing))];
    }

    /** @return list<string> the variables a body uses */
    public static function variablesIn(string $body): array
    {
        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', $body, $m);

        return array_values(array_intersect(self::VARIABLES, array_unique($m[1])));
    }
}
