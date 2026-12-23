<?php

declare(strict_types=1);

namespace App\Support\Mail;

/** Every address an email may link to: Trik's own, from config (the seller app, the marketing site, Trik HQ). */
final class MailLinks
{
    public static function app(string $path = ''): string
    {
        return self::base('app.frontend_url').$path;
    }

    /** A page of Trik HQ, for staff emails only. */
    public static function hq(string $path = ''): string
    {
        return self::base('app.hq_url').$path;
    }

    /** The Help Center, or one of its guides, in the email's language. */
    public static function help(string $guide = ''): string
    {
        return self::site('/help'.($guide !== '' ? '/'.$guide : ''));
    }

    public static function privacy(): string
    {
        return self::site('/privacy');
    }

    /** The marketing site: Arabic at the root, English under /en. */
    private static function site(string $path): string
    {
        return self::base('app.site_url').(MailText::rtl() ? '' : '/en').$path;
    }

    private static function base(string $key): string
    {
        return rtrim((string) config($key), '/');
    }
}
