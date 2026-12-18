<?php

declare(strict_types=1);

namespace Modules\Ai\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Ai\Application\Exceptions\AiBudgetReached;
use Modules\Ai\Application\Exceptions\AiUnavailable;

/** How the AI endpoints answer when the model can't be used, and their rate limit. */
trait ModelErrors
{
    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private static function model(callable $call): mixed
    {
        try {
            return $call();
        } catch (AiBudgetReached $e) {
            throw Problem::make(409, 'ai-budget-reached', 'This month\'s AI budget is spent. Raise it in the AI settings or wait for next month.',
                ['spent_micros' => $e->spentMicros, 'budget_micros' => $e->budgetMicros]);
        } catch (AiUnavailable $e) {
            throw Problem::make(503, 'ai-unavailable', 'The AI assistant is not available right now. Try again later.', ['reason' => $e->reason]);
        }
    }

    /** Per person and workspace (runs after the workspace check: the key is a verified workspace). */
    private static function throttle(string $workspaceId, string $userId): void
    {
        $key = 'ai-assist:'.$workspaceId.':'.$userId;
        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('ai.assist_rate_per_minute', 30)))) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many AI requests: try again in a minute.', [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
    }
}
