<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/**
 * The link of the ad or post a Click-to-WhatsApp chat came from (Meta's referral `source_url`). It comes from outside and
 * a screen shows it as a link, so the API only ever returns an absolute `https:` URL with a host (no `javascript:`,
 * `data:`, `http:`, relative or malformed values); anything else reads as null. Applied when the referral is stored and
 * again when it is read (rows kept before this rule).
 */
final class AdSourceUrl
{
    public static function https(mixed $url): ?string
    {
        if (! is_string($url) || $url === '' || mb_strlen($url) > 500 || preg_match('/[\s\x00-\x1F\x7F]/u', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return filter_var($url, FILTER_VALIDATE_URL) === false ? null : $url;
    }
}
