<?php

declare(strict_types=1);

namespace App\Support\Webhooks;

/** A webhook address as logs and audit entries show it: the host and path only (a query may carry a token). */
final class UrlForLog
{
    public static function of(string $url): string
    {
        $p = parse_url($url) ?: [];

        return ($p['host'] ?? '').($p['path'] ?? '');
    }
}
