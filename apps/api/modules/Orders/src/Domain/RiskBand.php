<?php

declare(strict_types=1);

namespace Modules\Orders\Domain;

/**
 * An order's refusal risk in one word, relative to the seller's own limit: `high` from the limit up, `medium` in the 20
 * points under it, `low` below that.
 */
enum RiskBand: string
{
    public const int MEDIUM_WIDTH = 20;

    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';

    public static function of(?int $score, int $high): ?self
    {
        return match (true) {
            $score === null => null,
            $score >= $high => self::High,
            $score >= self::mediumFrom($high) => self::Medium,
            default => self::Low,
        };
    }

    public static function mediumFrom(int $high): int
    {
        return max(0, $high - self::MEDIUM_WIDTH);
    }

    /** @return array{0: int|null, 1: int|null} the band's scores: from (included) and to (excluded); null: open-ended */
    public function range(int $high): array
    {
        return match ($this) {
            self::High => [$high, null],
            self::Medium => [self::mediumFrom($high), $high],
            self::Low => [null, self::mediumFrom($high)],
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $b): string => $b->value, self::cases());
    }
}
