<?php

declare(strict_types=1);

namespace App\Support\Observability;

use Illuminate\Container\Container;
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
 *    last three digits (`***123`);
 *  - WhatsApp message ids (`wamid.…`) hold the customer's number in base64: each becomes `wamid_` and 12 letters, the
 *    same ones wherever the message is named (messageIds()).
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

    /**
     * A message id in any of its spellings: in JSON (`\/` for `/`), in an address (`%2F`, `%2B`, `%3D`), with the dots of
     * Trik's own ids (`wamid.lab.…`), or cut short.
     */
    private const string MESSAGE_ID = '#wamid(?:\.(?:[A-Za-z0-9+/_-]++|\\\\++/|%2[BF])++)++(?:=|%3D){0,2}#i';

    /**
     * The number of an id that lost its beginning: nine digits or more in base64. PostgreSQL quotes the 50 characters
     * before the place where a JSON goes wrong, and an id can be cut anywhere there.
     */
    private const string ENCODED_NUMBER = '/(?:[MNO][DTjz][AEIMQUYcgk][w-z0-5]){3,}+/';

    /** Arabic-Indic (U+0660–0669) and Extended Arabic-Indic (U+06F0–06F9) digits, as UTF-8 bytes. */
    private const string EASTERN_DIGIT = '/\xD9[\xA0-\xA9]|\xDB[\xB0-\xB9]/';

    public static function text(string $value): string
    {
        if ($value === '') {
            return $value;
        }
        $value = self::messageIds($value);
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

    /**
     * Replaces WhatsApp's message ids by a short form that can't be read back, but is the same for the same message, so
     * its log lines are still found together. Keyed (HMAC with APP_KEY): with a plain hash, whoever has the log could try
     * out numbers, or recognise an id seen elsewhere. The Go services write the same form where they have APP_KEY
     * (services/internal/platform/log.go). It changes when APP_KEY does. Letters only: masks that look for digits
     * leave it alone. What is left of an id that was cut at its beginning loses the number in it.
     */
    public static function messageIds(string $value): string
    {
        if (stripos($value, 'wamid.') !== false) {
            $value = preg_replace_callback(self::MESSAGE_ID, function (array $m): string {
                $id = rtrim(str_ireplace(['\\', '%2F', '%2B', '%3D'], ['', '/', '+', '='], $m[0]), '=');

                return 'wamid_'.strtr(substr(hash_hmac('sha256', 'message id in a log|'.$id, self::key()), 0, 12), '0123456789', 'ghijklmnop');
            }, $value) ?? self::MASK;
        }

        return preg_replace(self::ENCODED_NUMBER, '***', $value) ?? self::MASK;
    }

    private static function key(): string
    {
        static $none = null;
        $key = Container::getInstance()->bound('config') ? config('app.key') : null;

        return is_string($key) && $key !== '' ? $key : $none ??= random_bytes(32); // without one: this process's own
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
        for ($x = $e; $x !== null; $x = $x->getPrevious()) { // all of them: kept as it is, all of them are written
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
        $out = [];
        foreach ($data as $key => $value) {
            $out[is_string($key) ? self::messageIds($key) : $key] = match (true) {
                self::isSecretKey($key) && $value !== null && $value !== '' && ! is_bool($value) => self::MASK,
                is_string($value) => self::text($value),
                is_array($value) => $depth >= 6 ? '[…]' : self::array($value, $depth + 1),
                $value instanceof Throwable => self::throwable($value), // its message can quote personal data
                default => $value,
            };
        }

        return $out;
    }
}
