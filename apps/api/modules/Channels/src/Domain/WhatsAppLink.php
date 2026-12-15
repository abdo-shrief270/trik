<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/** The click-to-chat address: always wa.me, always the workspace's own number (never anything from the request). */
final class WhatsAppLink
{
    public static function to(string $phoneDigits, string $text): ?string
    {
        if (preg_match('/^[0-9]{6,15}$/', $phoneDigits) !== 1) {
            return null;
        }

        return 'https://wa.me/'.$phoneDigits.($text === '' ? '' : '?text='.rawurlencode($text));
    }

    /** `ar` unless the visitor asks for English (`?l=en`, or English before Arabic in Accept-Language). */
    public static function language(?string $param, ?string $acceptLanguage): string
    {
        if ($param === 'en' || $param === 'ar') {
            return $param;
        }
        $header = strtolower((string) $acceptLanguage);
        $en = strpos($header, 'en');
        $ar = strpos($header, 'ar');

        return $en !== false && ($ar === false || $en < $ar) ? 'en' : 'ar';
    }
}
