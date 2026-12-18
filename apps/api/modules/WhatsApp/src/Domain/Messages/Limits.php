<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Messages;

use InvalidArgumentException;

/** WhatsApp's length rules for message parts (#66), checked before anything is queued. */
final class Limits
{
    public static function text(string $value, int $max, string $what): void
    {
        if (trim($value) === '' || mb_strlen($value) > $max) {
            throw new InvalidArgumentException("{$what} must be 1 to {$max} characters.");
        }
    }

    public static function optional(?string $value, int $max, string $what): void
    {
        if ($value !== null) {
            self::text($value, $max, $what);
        }
    }

    /** An https link WhatsApp can fetch (header images, link buttons). */
    public static function link(?string $url, string $what, int $max = 2000): void
    {
        if ($url === null) {
            return;
        }
        $parts = parse_url($url);
        if (strlen($url) > $max || ! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException("{$what} must be an https link of up to {$max} characters.");
        }
    }
}
