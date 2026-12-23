<?php

declare(strict_types=1);

namespace App\Support\Mail;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\HtmlString;

/**
 * Text helpers of the emails (ui-refresh E1–E16), in the language the email is being written in (app()->getLocale()).
 *
 * Two marks survive into a text and become HTML only in html(), after escaping: `**bold**`, and the Unicode isolates
 * ltr() puts around phones, emails and codes inside Arabic. A value that holds them can at most be bold.
 */
final class MailText
{
    private const string LRI = "\u{2066}";

    private const string PDI = "\u{2069}";

    /** First words that are only half a given name: "عبد الرحمن", "Abu Bakr". */
    private const array HALF_NAMES = ['عبد', 'أبو', 'ابو', 'أم', 'ام', 'abd', 'abdel', 'abdul', 'abu', 'abou', 'el', 'al', 'um', 'umm'];

    /**
     * A name typed by a person, for an email: letters, digits, spaces and plain punctuation only. No Markdown, HTML or
     * address a mail client would turn into a link ("evil.com" becomes "evil . com").
     */
    public static function plain(string $text): string
    {
        $text = (string) preg_replace('/[^\p{L}\p{N}\p{M} .,+\-&\'’]/u', ' ', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        // look-arounds: every dot of "x.t.co" is taken apart, also after an accent or a one-letter label
        $text = (string) preg_replace('/(?<=[\p{L}\p{N}\p{M}\-])\.(?=\p{L})/u', ' . ', $text);

        return trim(mb_substr($text, 0, 80));
    }

    /** One line of text someone typed, kept as typed but without control or direction characters (escaped in html()). */
    public static function line(string $text, int $max = 200): string
    {
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $text);

        return trim(mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text);
    }

    public static function firstName(string $name): string
    {
        $words = explode(' ', self::plain($name));
        $first = $words[0];

        return isset($words[1]) && in_array(mb_strtolower($first), self::HALF_NAMES, true) ? "{$first} {$words[1]}" : $first;
    }

    /** A phone, email, address or code: always left to right, also inside Arabic. */
    public static function ltr(string $value): string
    {
        return $value !== '' && self::rtl() ? self::LRI.$value.self::PDI : $value;
    }

    public static function rtl(): bool
    {
        return app()->getLocale() === 'ar';
    }

    /** Escaped, then the two marks as HTML. */
    public static function html(string $text): HtmlString
    {
        $html = e($text);
        $html = (string) preg_replace('/\*\*(.+?)\*\*/u', '<strong style="font-weight:600">$1</strong>', $html);
        $html = (string) preg_replace('/\x{2066}([^\x{2066}\x{2069}]*)\x{2069}/u', '<bdi dir="ltr">$1</bdi>', $html);

        return new HtmlString($html);
    }

    /** For the plain-text part: without the bold marks. */
    public static function text(string $text): string
    {
        return (string) preg_replace('/\*\*(.+?)\*\*/u', '$1', $text);
    }

    /** "29 December 2026" */
    public static function day(DateTimeInterface|string $at, string $timezone = 'UTC'): string
    {
        return self::format($at, $timezone, 'D MMMM YYYY');
    }

    /** "29 December" */
    public static function dayMonth(DateTimeInterface|string $at, string $timezone = 'UTC'): string
    {
        return self::format($at, $timezone, 'D MMMM');
    }

    /** "December" */
    public static function monthName(string $day): string
    {
        return self::format($day, 'UTC', 'MMMM');
    }

    /** "Friday" */
    public static function weekday(DateTimeInterface|string $at, string $timezone = 'UTC'): string
    {
        return self::format($at, $timezone, 'dddd');
    }

    /** "22 December 2026, 10:42 (Cairo time)" */
    public static function moment(DateTimeInterface|string $at, string $timezone = 'UTC'): string
    {
        return self::format($at, $timezone, 'D MMMM YYYY').(self::rtl() ? '، ' : ', ').self::time($at, $timezone);
    }

    /** "10:42 (Cairo time)" */
    public static function time(DateTimeInterface|string $at, string $timezone = 'UTC'): string
    {
        return self::format($at, $timezone, 'HH:mm').' ('.self::zone($timezone).')';
    }

    /** "14 to 20 December 2026", "28 November to 4 December 2026"; one day alone. Calendar days, no time zone. */
    public static function range(string $from, string $to): string
    {
        if ($from === $to) {
            return self::day($to);
        }
        $a = CarbonImmutable::parse($from);
        $b = CarbonImmutable::parse($to);
        $start = self::format($a, 'UTC', match (true) {
            $a->isSameMonth($b) => 'D',
            $a->isSameYear($b) => 'D MMMM',
            default => 'D MMMM YYYY',
        });

        return (string) __('mail.range', ['from' => $start, 'to' => self::day($b)]);
    }

    private static function zone(string $timezone): string
    {
        $key = 'mail.zones.'.$timezone;
        $name = __($key);

        return is_string($name) && $name !== $key ? $name : $timezone;
    }

    private static function format(DateTimeInterface|string $at, string $timezone, string $format): string
    {
        // Carbon writes Arabic month names with Western digits, as the brand asks
        return CarbonImmutable::parse($at)->setTimezone($timezone)->settings(['locale' => app()->getLocale()])->isoFormat($format);
    }
}
