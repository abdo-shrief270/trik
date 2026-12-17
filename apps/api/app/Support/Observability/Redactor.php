<?php

declare(strict_types=1);

namespace App\Support\Observability;

/**
 * Masks personal data and secrets before they leave the process in a log line or an error report (#31):
 *  - values under secret-looking keys (password, token, secret, authorization, cookie, api key, credentials, otp…)
 *    become `[redacted]`, whatever they hold;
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
    private const string PHONE = '/(?<![\w.-])(?:(?:\+|00)?20|0)1[0125]\d{8}(?![\w-])|(?<![\w.-])\+\d[\d \-]{8,16}\d(?![\w-])/';

    public static function text(string $value): string
    {
        if ($value === '' || (! str_contains($value, '@') && preg_match('/\d{9}/', (string) preg_replace('/[ \-]/', '', $value)) !== 1)) {
            return $value; // fast path: nothing that can be an email or a phone
        }

        $value = (string) preg_replace(self::EMAIL, '$1***@$2', $value);

        return (string) preg_replace_callback(self::PHONE, fn (array $m): string => '***'.substr((string) preg_replace('/\D/', '', $m[0]), -3), $value);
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
