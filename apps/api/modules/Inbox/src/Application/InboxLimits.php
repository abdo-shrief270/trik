<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

/**
 * Per-person limits on the inbox's chatty endpoints (search, presence heartbeats). Called in the controller, after
 * the workspace check (a `throttle:` route middleware would run before it and count an unverified header).
 */
final class InboxLimits
{
    public const int SEARCHES_PER_MINUTE = 30;

    public const int HEARTBEATS_PER_MINUTE = 120;

    public function __construct(private readonly RateLimiter $limiter) {}

    public function hit(string $name, string $workspaceId, string $userId, int $perMinute): void
    {
        $key = 'inbox-'.$name.':'.$workspaceId.':'.$userId;

        if ($this->limiter->tooManyAttempts($key, $perMinute)) {
            throw new ThrottleRequestsException('Too many requests. Try again in a minute.', null, [
                'Retry-After' => (string) max(1, $this->limiter->availableIn($key)),
                'X-RateLimit-Limit' => (string) $perMinute,
                'X-RateLimit-Remaining' => '0',
            ]);
        }
        $this->limiter->hit($key, 60);
    }
}
