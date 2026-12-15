<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain;

/**
 * Meta's messaging limits (#54): how many unique customers a number may start conversations with in a rolling 24 hours,
 * and the quality rating that moves it. Values as Meta writes them (TIER_1K, GREEN…).
 */
final class MessagingTier
{
    private const array LIMITS = [
        'TIER_50' => 50, 'TIER_250' => 250, 'TIER_1K' => 1_000, 'TIER_2K' => 2_000, 'TIER_10K' => 10_000,
        'TIER_100K' => 100_000, 'TIER_UNLIMITED' => null,
    ];

    /** Worst first: a move to a higher index is a drop. */
    private const array QUALITY = ['GREEN' => 0, 'YELLOW' => 1, 'RED' => 2];

    /** Messages per second: Meta's default and the higher throughput a number gets once upgraded. */
    public const int STANDARD_MPS = 80;

    public const int HIGH_MPS = 1_000;

    /** A tier Meta names, normalised (`TIER_1K`), or null for anything else. Meta also writes `1K`, `tier_1k`. */
    public static function normalise(?string $tier): ?string
    {
        if ($tier === null || trim($tier) === '') {
            return null;
        }
        $t = strtoupper(trim($tier));
        $t = str_starts_with($t, 'TIER_') ? $t : 'TIER_'.$t;

        return array_key_exists($t, self::LIMITS) ? $t : null;
    }

    /** Unique customers a day for the tier; null when unlimited or unknown. */
    public static function limit(?string $tier): ?int
    {
        $t = self::normalise($tier);

        return $t === null ? null : self::LIMITS[$t];
    }

    public static function quality(?string $rating): ?string
    {
        $r = strtoupper(trim((string) $rating));

        return array_key_exists($r, self::QUALITY) ? $r : ($r === 'UNKNOWN' ? 'UNKNOWN' : null);
    }

    /** True when the rating got worse (GREEN → YELLOW → RED). Unknown ratings never count as a drop. */
    public static function qualityDropped(?string $before, ?string $after): bool
    {
        $b = self::QUALITY[strtoupper((string) $before)] ?? null;
        $a = self::QUALITY[strtoupper((string) $after)] ?? null;

        return $b !== null && $a !== null && $a > $b;
    }

    public static function messagesPerSecond(?string $throughputLevel, int $standard = self::STANDARD_MPS): int
    {
        return strtoupper((string) $throughputLevel) === 'HIGH' ? self::HIGH_MPS : $standard;
    }
}
