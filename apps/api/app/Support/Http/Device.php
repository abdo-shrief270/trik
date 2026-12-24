<?php

declare(strict_types=1);

namespace App\Support\Http;

/** The browser and system of a user agent: enough to recognise a device, nothing more. Known names only, never its text. */
final class Device
{
    /** @return array{browser: string|null, os: string|null} */
    public static function of(string $ua): array
    {
        return [
            'browser' => match (true) {
                str_contains($ua, 'Edg/') => 'Edge',
                str_contains($ua, 'OPR/') => 'Opera',
                str_contains($ua, 'Chrome/') => 'Chrome',
                str_contains($ua, 'Firefox/') => 'Firefox',
                str_contains($ua, 'Safari/') => 'Safari',
                default => null,
            },
            'os' => match (true) {
                str_contains($ua, 'Android') => 'Android',
                str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
                str_contains($ua, 'Windows') => 'Windows',
                str_contains($ua, 'Mac OS') => 'macOS',
                str_contains($ua, 'Linux') => 'Linux',
                default => null,
            },
        ];
    }
}
