<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\BotCheck\BotCheck;
use App\Support\BotCheck\BotCheckUnavailable;
use App\Support\Http\Problem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "bot-check:<action>" (#364): while bot protection is on (services.turnstile: TURNSTILE_ENABLED and a secret key),
 * the form's Turnstile token (`cf-turnstile-response`) must pass before anything else runs: no validation answer
 * (an email that is taken…) and no email goes out for a script. Off: nothing changes.
 */
final class VerifyBotCheck
{
    public const string FIELD = 'cf-turnstile-response';

    public function handle(Request $request, Closure $next, string $action): Response
    {
        if (! self::enabled()) {
            return $next($request);
        }

        $token = $request->input(self::FIELD);
        if (! is_string($token) || $token === '' || strlen($token) > 2048) {
            throw Problem::unprocessable('bot-check-failed', 'Complete the check that you are not a robot, then try again.');
        }

        try {
            $passed = app(BotCheck::class)->verify($token, $request->ip(), $action);
        } catch (BotCheckUnavailable) {
            // a 5xx problem: reported (logs, error tracker) by the exception handler
            throw Problem::make(503, 'bot-check-unavailable', 'We could not check that you are not a robot just now. Try again in a minute.');
        }
        if (! $passed) {
            throw Problem::unprocessable('bot-check-failed', 'Complete the check that you are not a robot, then try again.');
        }

        return $next($request);
    }

    public static function enabled(): bool
    {
        return (bool) config('services.turnstile.enabled') && trim((string) config('services.turnstile.secret_key')) !== '';
    }
}
