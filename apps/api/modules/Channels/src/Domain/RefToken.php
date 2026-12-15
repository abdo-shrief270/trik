<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/**
 * The chat link's reference at the end of the prefilled message ("ref: k7x2q9ab3m"): the customer sees it and sends it,
 * which tells Trik where the conversation came from. Kept in the message as the customer sent it (it is what they
 * wrote); the inbox shows the source next to the conversation.
 */
final class RefToken
{
    public static function append(string $message, string $code): string
    {
        $message = trim($message);

        return ($message === '' ? '' : $message."\n\n").'ref: '.$code;
    }

    /** The first chat link code a message carries, or null. */
    public static function find(?string $text): ?string
    {
        if ($text === null || stripos($text, 'ref') === false) {
            return null;
        }

        return preg_match('/\bref\s*[:：]?\s*('.LinkCode::PATTERN.'{'.LinkCode::LENGTH.'})\b/iu', $text, $m) === 1 ? strtolower($m[1]) : null;
    }
}
