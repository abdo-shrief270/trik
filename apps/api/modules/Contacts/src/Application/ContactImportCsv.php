<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use InvalidArgumentException;
use Modules\Contacts\Domain\AttributeType;
use Modules\Contacts\Domain\ContactLanguage;
use Modules\WhatsApp\Domain\PhoneNumber;
use UConverter;

/**
 * Reads a seller's contacts spreadsheet saved as CSV (#55): a header row names the columns, in English or Arabic
 * (phone/موبايل/رقم…, name/الاسم, email/البريد/ايميل, language/اللغة, and the custom attributes by key or label); without
 * one, the first column is the phone and the second the name. Comma, semicolon or tab; UTF-8, UTF-16 or Windows-1256. Phones are normalised like the
 * rest of Trik (PhoneNumber: default country code, Arabic-Indic digits) and deduplicated (the first row wins); a row
 * without a valid phone is refused, a bad email, language or attribute cell is reported and left out of its row.
 */
final class ContactImportCsv
{
    public const int MAX_ERRORS = 100;

    public const int PREVIEW = 20;

    private const string PHONE = '/phone|mobile|whats|tel|number|cell|هاتف|موبايل|رقم|جوال|واتس|تليفون|تلفون|محمول/iu';

    private const string NAME = '/^(name|full ?name|customer|customer ?name|client|الاسم|اسم|الإسم|إسم|اسم العميل|العميل|الاسم بالكامل)$/iu';

    private const string EMAIL = '/^(e-?mail|e-?mail ?address|mail|البريد|البريد الالكتروني|البريد الإلكتروني|ايميل|إيميل|الايميل|الإيميل|الميل)$/iu';

    private const string LANGUAGE = '/^(lang|language|اللغة|اللغه|لغة|لغه)$/iu';

    /**
     * @param  array<string, array{key: string, label: string, type: string, options: list<string>}>  $schema  attribute key => definition
     * @return array{
     *     contacts: list<array{phone: string, name: string|null, email: string|null, language: string|null, attributes: array<string, string|int|float>}>,
     *     rows: int, duplicates: int, rejected: int,
     *     errors: list<array{line: int, column: string|null, value: string, reason: string}>,
     *     columns: array{phone: string|null, name: string|null, email: string|null, language: string|null, attributes: array<string, string>, ignored: list<string>}
     * }
     *
     * @throws InvalidArgumentException when the file has more than $maxRows rows
     */
    public static function read(string $contents, string $defaultCountryCode, array $schema, int $maxRows): array
    {
        $contents = self::utf8($contents);
        $lines = preg_split('/\r\n|\r|\n/', $contents) ?: [];
        $first = null;
        foreach ($lines as $i => $line) {
            if (trim($line) !== '') {
                $first = $i;
                break;
            }
        }
        $delimiter = self::delimiter($first === null ? '' : $lines[$first]);
        $map = ['phone' => 0, 'name' => 1, 'email' => null, 'language' => null, 'attributes' => []];
        $columns = ['phone' => null, 'name' => null, 'email' => null, 'language' => null, 'attributes' => [], 'ignored' => []];
        $headerLine = null;

        if ($first !== null) {
            $cells = array_map(fn (?string $c): string => trim((string) $c), str_getcsv($lines[$first], $delimiter, '"', ''));
            if (self::isHeader($cells)) {
                $headerLine = $first;
                [$map, $columns] = self::mapHeader($cells, $schema);
            }
        }

        $contacts = [];
        $rows = 0;
        $duplicates = 0;
        $rejected = 0;
        $errors = [];
        $error = function (int $line, ?string $column, string $value, string $reason) use (&$errors): void {
            if (count($errors) < self::MAX_ERRORS) {
                $errors[] = ['line' => $line + 1, 'column' => $column, 'value' => mb_substr($value, 0, 40), 'reason' => $reason];
            }
        };

        foreach ($lines as $index => $line) {
            if ($index === $headerLine || trim(str_replace($delimiter, '', $line), " \t\"") === '') {
                continue; // blank, or only separators (a spreadsheet's empty row)
            }
            if (++$rows > $maxRows) {
                throw new InvalidArgumentException("More than {$maxRows} rows: split the file.");
            }
            $cells = str_getcsv($line, $delimiter, '"', '');
            $cell = fn (?int $i): string => $i === null ? '' : trim((string) ($cells[$i] ?? ''));

            $phoneText = $cell($map['phone']);
            if ($phoneText === '') {
                $rejected++;
                $error($index, $columns['phone'], '', 'missing-phone');

                continue;
            }
            try {
                $phone = PhoneNumber::fromString(PhoneNumber::westernDigits($phoneText), $defaultCountryCode)->digits;
            } catch (InvalidArgumentException) {
                $rejected++;
                $error($index, $columns['phone'], $phoneText, 'invalid-phone');

                continue;
            }
            if (isset($contacts[$phone])) {
                $duplicates++;

                continue;
            }

            $name = mb_substr($cell($map['name']), 0, 255);
            $email = mb_strtolower($cell($map['email']));
            if ($email !== '' && (mb_strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
                $error($index, $columns['email'], $email, 'invalid-email');
                $email = '';
            }
            $languageText = $cell($map['language']);
            $language = $languageText === '' ? null : ContactLanguage::parse($languageText);
            if ($languageText !== '' && $language === null) {
                $error($index, $columns['language'], $languageText, 'invalid-language');
            }
            $attributes = [];
            foreach ($map['attributes'] as $key => $i) {
                $text = $cell($i);
                if ($text === '') {
                    continue;
                }
                $value = AttributeType::from($schema[$key]['type'])->normalize($text, $schema[$key]['options']);
                if ($value === null) {
                    $error($index, $columns['attributes'][$key], $text, 'invalid-attribute');

                    continue;
                }
                $attributes[$key] = $value;
            }

            $contacts[$phone] = ['phone' => (string) $phone, 'name' => $name === '' ? null : $name, 'email' => $email === '' ? null : $email, 'language' => $language, 'attributes' => $attributes];
        }

        return ['contacts' => array_values($contacts), 'rows' => $rows, 'duplicates' => $duplicates, 'rejected' => $rejected, 'errors' => $errors, 'columns' => $columns];
    }

    /**
     * A first row with letters and no phone number in it.
     *
     * @param  list<string>  $cells
     */
    private static function isHeader(array $cells): bool
    {
        $text = implode(' ', $cells);
        if (preg_match('/\p{L}/u', $text) !== 1) {
            return false;
        }
        foreach ($cells as $c) {
            if (strlen((string) preg_replace('/\D+/', '', PhoneNumber::westernDigits($c))) >= 6) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $cells
     * @param  array<string, array{key: string, label: string, type: string, options: list<string>}>  $schema
     * @return array{0: array{phone: int|null, name: int|null, email: int|null, language: int|null, attributes: array<string, int>}, 1: array{phone: string|null, name: string|null, email: string|null, language: string|null, attributes: array<string, string>, ignored: list<string>}}
     */
    private static function mapHeader(array $cells, array $schema): array
    {
        $map = ['phone' => null, 'name' => null, 'email' => null, 'language' => null, 'attributes' => []];
        $columns = ['phone' => null, 'name' => null, 'email' => null, 'language' => null, 'attributes' => [], 'ignored' => []];
        $byName = [];
        foreach ($schema as $key => $d) {
            $byName[mb_strtolower($key)] = $key;
            $byName[mb_strtolower(trim($d['label']))] = $key;
        }

        foreach ($cells as $i => $header) {
            $h = mb_strtolower(trim($header));
            if ($h === '') {
                continue;
            }
            $attribute = $byName[$h] ?? null;
            $field = match (true) {
                $attribute !== null && ! isset($map['attributes'][$attribute]) => 'attribute',
                $map['name'] === null && preg_match(self::NAME, $h) === 1 => 'name',
                $map['email'] === null && preg_match(self::EMAIL, $h) === 1 => 'email',
                $map['language'] === null && preg_match(self::LANGUAGE, $h) === 1 => 'language',
                $map['phone'] === null && preg_match(self::PHONE, $h) === 1 => 'phone',
                default => null,
            };
            if ($field === 'attribute' && $attribute !== null) {
                $map['attributes'][$attribute] = $i;
                $columns['attributes'][$attribute] = $header;
            } elseif ($field !== null) {
                $map[$field] = $i;
                $columns[$field] = $header;
            } else {
                $columns['ignored'][] = $header;
            }
        }

        return [$map, $columns];
    }

    /**
     * The file as UTF-8: a UTF-8 file (its byte-order mark dropped), a UTF-16 file with its mark (Excel's "Unicode text"),
     * or else Windows-1256, what Excel on an Arabic Windows saves as "CSV" (read as UTF-8 its Arabic would turn into ?).
     */
    private static function utf8(string $contents): string
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            return mb_scrub(substr($contents, 3), 'UTF-8');
        }
        if (str_starts_with($contents, "\xFF\xFE") || str_starts_with($contents, "\xFE\xFF")) {
            return mb_scrub(mb_convert_encoding(substr($contents, 2), 'UTF-8', str_starts_with($contents, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE'), 'UTF-8');
        }
        if (mb_check_encoding($contents, 'UTF-8')) {
            return $contents;
        }
        $converted = UConverter::transcode($contents, 'UTF-8', 'windows-1256');

        return mb_scrub(is_string($converted) ? $converted : $contents, 'UTF-8');
    }

    private static function delimiter(string $firstLine): string
    {
        $counts = ["\t" => substr_count($firstLine, "\t"), ';' => substr_count($firstLine, ';'), ',' => substr_count($firstLine, ',')];
        arsort($counts);
        $best = (string) array_key_first($counts);

        return $counts[$best] > 0 ? $best : ',';
    }
}
