<?php

declare(strict_types=1);

namespace App\Support\Observability;

use Throwable;

/**
 * Masks personal data and secrets before they leave the process in a log line or an error report (#31):
 *  - values under secret-looking keys (password, token, secret, authorization, cookie, api key, credentials, otp…)
 *    become `[redacted]`, whatever they hold;
 *  - in text (messages, exception messages): `Bearer`/`Basic` credentials, `token=…`/`"password":"…"` pairs (query
 *    strings, JSON bodies quoted in an error) and JWTs;
 *  - Arabic-Indic digits are read as Western ones (a number typed in Arabic is still a phone number);
 *
 *  - email addresses keep their first letter and domain (`a***@example.com`);
 *  - phone numbers (Egyptian mobiles in local or international form, and any `+` number of 10–15 digits) keep their
 *    last three digits (`***123`).
 * Ids (UUIDs), amounts and timestamps pass. Deliberately small and fast: it runs on every log record.
 */
final class Redactor
{
    public const string MASK = '[redacted]';

    private const string SECRET_KEYS = '/pass(word)?|secret|token|authori[sz]ation|cookie|api[_-]?key|credential|(^|[_-])otp($|[_-])|private[_-]?key|signature|^dsn$|turnstile/i';

    private const string EMAIL = '/\b([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*@([A-Za-z0-9.-]+\.[A-Za-z]{2,})\b/';

    /** Egyptian mobiles (01x…, 201x…, +201x…, 00201x…) and other international numbers written with a +. */
    private const string PHONE = '/(?<![\w.-])(?:(?:\+|00)?20[ -]?|0)1[0125](?:[ -]?\d){8}(?![\w-])|(?<![\w.-])\+\d[\d \-]{8,16}\d(?![\w-])/';

    /** A cheap test before the secret patterns below (one case-insensitive scan). */
    private const string SECRET_HINT = '/token|secret|passw|api.?key|signature|bearer|basic |eyJ/i';

    /** @var array<string, string> pattern => replacement */
    private const array SECRET_TEXT = [
        '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=|-]{6,}/i' => '$1 [redacted]',
        '/([A-Za-z_-]*(?:token|secret|password|passwd|api[_-]?key|apikey|signature)["\']?\s*[=:]\s*["\']?)[^&\s"\',;}]+/i' => '$1[redacted]',
        '/\beyJ[A-Za-z0-9_-]{6,}\.[A-Za-z0-9_-]{6,}\.[A-Za-z0-9_-]+/' => '[redacted]',
    ];

    /** Arabic-Indic (U+0660–0669) and Extended Arabic-Indic (U+06F0–06F9) digits, as UTF-8 bytes. */
    private const string EASTERN_DIGIT = '/\xD9[\xA0-\xA9]|\xDB[\xB0-\xB9]/';

    public static function text(string $value): string
    {
        if ($value === '') {
            return $value;
        }
        if (preg_match(self::EASTERN_DIGIT, $value) === 1) {
            $value = self::westernDigits($value);
        }
        if (preg_match(self::SECRET_HINT, $value) === 1) {
            $value = (string) preg_replace(array_keys(self::SECRET_TEXT), array_values(self::SECRET_TEXT), $value);
        }
        if (! str_contains($value, '@') && preg_match('/\d{9}/', (string) preg_replace('/[ \-]/', '', $value)) !== 1) {
            return $value; // fast path: nothing that can be an email or a phone
        }

        $value = (string) preg_replace(self::EMAIL, '$1***@$2', $value);

        return (string) preg_replace_callback(self::PHONE, fn (array $m): string => '***'.substr((string) preg_replace('/\D/', '', $m[0]), -3), $value);
    }

    private static function westernDigits(string $value): string
    {
        $map = [];
        for ($d = 0; $d <= 9; $d++) {
            $map[mb_chr(0x0660 + $d)] = (string) $d;
            $map[mb_chr(0x06F0 + $d)] = (string) $d;
        }

        return strtr($value, $map);
    }

    /**
     * A logged exception (Laravel puts it under `exception`) whose message, or a previous one's, holds personal data or
     * a secret (a QueryException quotes its bindings): replaced by what the log formatters would write for it (class,
     * masked message, code, file, the frames' files and lines; never arguments). Otherwise kept as it is.
     *
     * @return Throwable|array<string, mixed>
     */
    public static function throwable(Throwable $e): Throwable|array
    {
        $changed = false;
        for ($x = $e, $n = 0; $x !== null && $n < 5; $x = $x->getPrevious(), $n++) {
            if (self::text($x->getMessage()) !== $x->getMessage()) {
                $changed = true;
                break;
            }
        }

        return $changed ? self::normalized($e, 0) : $e;
    }

    /** @return array<string, mixed> */
    private static function normalized(Throwable $e, int $depth): array
    {
        $base = dirname(__DIR__, 3).'/'; // the app's root (app/Support/Observability → apps/api)
        $data = [
            'class' => $e::class,
            'message' => self::text($e->getMessage()),
            'code' => (int) $e->getCode(),
            'file' => str_replace($base, '', $e->getFile()).':'.$e->getLine(),
            'trace' => array_values(array_filter(array_map(
                fn (array $f): ?string => isset($f['file']) ? str_replace($base, '', (string) $f['file']).':'.($f['line'] ?? 0) : null,
                array_slice($e->getTrace(), 0, 50),
            ))),
        ];
        if (($previous = $e->getPrevious()) !== null && $depth < 4) {
            $data['previous'] = self::normalized($previous, $depth + 1);
        }

        return $data;
    }

    public static function isSecretKey(string|int $key): bool
    {
        return is_string($key) && preg_match(self::SECRET_KEYS, $key) === 1;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function array(array $data, int $depth = 0): array
    {
        foreach ($data as $key => $value) {
            if (self::isSecretKey($key) && $value !== null && $value !== '' && ! is_bool($value)) {
                $data[$key] = self::MASK;
            } elseif (is_string($value)) {
                $data[$key] = self::text($value);
            } elseif (is_array($value)) {
                $data[$key] = $depth >= 6 ? '[…]' : self::array($value, $depth + 1);
            }
        }

        return $data;
    }
}
