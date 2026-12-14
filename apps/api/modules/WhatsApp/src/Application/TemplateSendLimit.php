<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

/**
 * The `template-sends` limiter: template sends from people (the inbox, the messages API), per workspace, default 120
 * a minute (`trik.whatsapp.template_sends_per_minute`). Templates are the messages that cost the seller money and the
 * ones Meta judges a number's quality on, so a stolen session or a runaway script can't send thousands.
 *
 * Applied in the controllers, not as `throttle:` middleware: Laravel sorts throttle middleware ahead of the workspace
 * check, which would key the count on an unverified header (anyone could spend another workspace's allowance), and
 * only template sends count, not text replies on the same route. A refusal is the usual 429 `rate-limited` with
 * Retry-After; Idempotency doesn't store it, so the client retries with the same key.
 */
final class TemplateSendLimit
{
    public const string NAME = 'template-sends';

    public function __construct(private readonly RateLimiter $limiter) {}

    /** The named limiter, registered by the service provider (resolve with app(): it runs per request under Octane). */
    public static function limit(Request $request): Limit
    {
        return Limit::perMinute(max(1, (int) config('trik.whatsapp.template_sends_per_minute', 120)))
            ->by(self::NAME.':'.app(TenantContext::class)->require());
    }

    /** Counts one template send in the current workspace, or refuses it (429). */
    public function hit(Request $request): void
    {
        $callback = $this->limiter->limiter(self::NAME);
        $limit = $callback === null ? self::limit($request) : $callback($request);

        if (! $limit instanceof Limit) {
            return;
        }

        $key = md5(self::NAME.$limit->key);

        if ($this->limiter->tooManyAttempts($key, $limit->maxAttempts)) {
            $retryAfter = max(1, $this->limiter->availableIn($key));

            throw new ThrottleRequestsException('Too many template messages from this workspace. Try again in a minute.', null, [
                'Retry-After' => (string) $retryAfter,
                'X-RateLimit-Limit' => (string) $limit->maxAttempts,
                'X-RateLimit-Remaining' => '0',
            ]);
        }

        $this->limiter->hit($key, $limit->decaySeconds);
    }
}
