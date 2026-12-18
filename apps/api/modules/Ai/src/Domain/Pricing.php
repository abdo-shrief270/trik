<?php

declare(strict_types=1);

namespace Modules\Ai\Domain;

/** Tokens and audio to money (millionths of a USD), rounded up so a call never counts as free. */
final class Pricing
{
    /**
     * @param  int  $inputPerMillion  micros per million input tokens (USD 2.00 = 2,000,000)
     * @param  int  $outputPerMillion  micros per million output tokens
     */
    public static function tokens(int $inputTokens, int $outputTokens, int $inputPerMillion, int $outputPerMillion): int
    {
        $total = $inputTokens * $inputPerMillion + $outputTokens * $outputPerMillion;

        return intdiv($total + 999_999, 1_000_000);
    }

    public static function audio(int $seconds, int $perMinute): int
    {
        return intdiv($seconds * $perMinute + 59, 60);
    }
}
