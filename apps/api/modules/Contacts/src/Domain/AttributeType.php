<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

/** The type of a custom contact attribute (#73), and the value it accepts. */
enum AttributeType: string
{
    case Text = 'text';
    case Number = 'number';
    case Date = 'date';
    case Select = 'select';

    public const int MAX_TEXT = 500;

    /**
     * The value as stored, or null when it isn't one of this type: text (trimmed, at most 500 characters), a finite number
     * (Western or Arabic-Indic digits, as a number), a date (YYYY-MM-DD, a real day), one of the select's options.
     *
     * @param  list<string>  $options
     */
    public function normalize(mixed $value, array $options = []): string|int|float|null
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        switch ($this) {
            case self::Text:
                return mb_strlen($text) <= self::MAX_TEXT ? $text : null;
            case self::Number:
                $digits = strtr($text, ['٫' => '.', '٬' => '', ',' => '', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                    '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
                if (preg_match('/^-?\d{1,15}(\.\d{1,6})?$/', $digits) !== 1) {
                    return null;
                }

                return str_contains($digits, '.') ? (float) $digits : (int) $digits;
            case self::Date:
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    return null;
                }

                return $text;
            case self::Select:
                foreach ($options as $option) {
                    if (mb_strtolower($option) === mb_strtolower($text)) {
                        return $option;
                    }
                }

                return null;
        }
    }
}
