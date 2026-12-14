<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use InvalidArgumentException;
use Modules\WhatsApp\Domain\PhoneNumber;

/**
 * Reads a seller's list of phone numbers for a consent import: one number per line, or a CSV whose phone column is
 * the first one or the one a header names (phone, mobile, whatsapp, رقم, موبايل…). Separators: comma, semicolon or
 * tab. Numbers are normalised like everywhere else (PhoneNumber: local numbers get the default country code;
 * Arabic-Indic digits are read as digits), duplicates counted once, and every refused row reported with its line.
 */
final class ConsentCsv
{
    public const MAX_ROWS = 50_000;

    /** Refused rows reported in detail (the count covers all of them). */
    public const MAX_ERRORS = 100;

    private const HEADER = '/phone|mobile|whats|tel|number|cell|هاتف|موبايل|رقم|جوال|واتس|تليفون|تلفون/iu';

    /**
     * @return array{phones: list<string>, rows: int, duplicates: int, rejected: int, errors: list<array{line: int, value: string, reason: string}>}
     *
     * @throws InvalidArgumentException when the file has more than MAX_ROWS rows
     */
    public static function read(string $contents, string $defaultCountryCode): array
    {
        $contents = mb_scrub((string) preg_replace('/^\xEF\xBB\xBF/', '', $contents), 'UTF-8');
        $lines = preg_split('/\r\n|\r|\n/', $contents) ?: [];
        $delimiter = self::delimiter($lines[0] ?? '');
        $column = 0;
        $phones = [];
        $rows = 0;
        $duplicates = 0;
        $rejected = 0;
        $errors = [];
        $first = true;

        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, $delimiter, '"', '');
            $value = trim((string) ($cells[$column] ?? ''));

            $isFirst = $first;
            $first = false;
            if ($isFirst && self::isHeader($value, $cells)) {
                foreach ($cells as $i => $cell) {
                    if (preg_match(self::HEADER, (string) $cell) === 1) {
                        $column = $i;
                        break;
                    }
                }

                continue;
            }

            if (++$rows > self::MAX_ROWS) {
                throw new InvalidArgumentException('More than '.self::MAX_ROWS.' rows: split the file.');
            }

            $reason = null;
            if ($value === '') {
                $reason = 'missing-phone';
            } else {
                try {
                    $digits = PhoneNumber::fromString(self::westernDigits($value), $defaultCountryCode)->digits;
                    if (isset($phones[$digits])) {
                        $duplicates++;
                    } else {
                        $phones[$digits] = true;
                    }
                } catch (InvalidArgumentException) {
                    $reason = 'invalid-phone';
                }
            }

            if ($reason !== null) {
                $rejected++;
                if (count($errors) < self::MAX_ERRORS) {
                    $errors[] = ['line' => $index + 1, 'value' => mb_substr($value, 0, 40), 'reason' => $reason];
                }
            }
        }

        return ['phones' => array_map('strval', array_keys($phones)), 'rows' => $rows, 'duplicates' => $duplicates, 'rejected' => $rejected, 'errors' => $errors];
    }

    private static function delimiter(string $firstLine): string
    {
        $counts = ["\t" => substr_count($firstLine, "\t"), ';' => substr_count($firstLine, ';'), ',' => substr_count($firstLine, ',')];
        arsort($counts);
        $best = (string) array_key_first($counts);

        return $counts[$best] > 0 ? $best : ',';
    }

    /**
     * A first row that holds no phone number but some letters (a header).
     *
     * @param  array<int, string|null>  $cells
     */
    private static function isHeader(string $value, array $cells): bool
    {
        return preg_match('/\p{L}/u', implode(' ', array_map('strval', $cells))) === 1 && strlen((string) preg_replace('/\D+/', '', self::westernDigits($value))) < 6;
    }

    private static function westernDigits(string $value): string
    {
        return strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }
}
