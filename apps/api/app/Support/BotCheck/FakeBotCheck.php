<?php

declare(strict_types=1);

namespace App\Support\BotCheck;

/**
 * Tests (and local runs without Cloudflare): `pass` (or `pass:<action>` for that action only) is a good token,
 * `unavailable` makes the checker unreachable, anything else is refused. Records what it was asked.
 */
final class FakeBotCheck implements BotCheck
{
    /** @var list<array{token: string, ip: ?string, action: string}> */
    public array $checked = [];

    public function verify(string $token, ?string $ip, string $action): bool
    {
        $this->checked[] = ['token' => $token, 'ip' => $ip, 'action' => $action];
        if ($token === 'unavailable') {
            throw new BotCheckUnavailable('fake: unavailable');
        }

        return $token === 'pass' || $token === 'pass:'.$action;
    }
}
