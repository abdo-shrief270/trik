<?php

declare(strict_types=1);

namespace App\Support\BotCheck;

/**
 * Checks a human-challenge token (#364): Cloudflare Turnstile in production (TurnstileBotCheck), a fake in tests
 * (FakeBotCheck). Throws BotCheckUnavailable when the checker can't be reached: callers fail closed.
 */
interface BotCheck
{
    public function verify(string $token, ?string $ip, string $action): bool;
}
