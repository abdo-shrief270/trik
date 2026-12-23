<?php

declare(strict_types=1);

namespace App\Support\BotCheck;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cloudflare Turnstile's server-side check (siteverify): the secret key, the token and the client's address. A token
 * is good once and for 300 seconds; Cloudflare says so in `success`. Cloudflare not answering (or answering 5xx) is
 * BotCheckUnavailable: the API sits behind Cloudflare, so when Cloudflare can't check, sign-ups wait (fail closed).
 *
 * The token must carry exactly the action the route asked for (`bot-check:<action>`): a token without an action, or
 * made for another form, is refused. A refusal logs Cloudflare's `error-codes` and the actions (never the token, the
 * secret or the address), so a misconfigured widget shows up in the logs.
 */
final class TurnstileBotCheck implements BotCheck
{
    public const string URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function verify(string $token, ?string $ip, string $action): bool
    {
        try {
            $response = Http::asForm()->timeout(5)->post(self::URL, array_filter([
                'secret' => (string) config('services.turnstile.secret_key'),
                'response' => $token,
                'remoteip' => $ip,
            ], fn (?string $v): bool => $v !== null && $v !== ''));
        } catch (ConnectionException $e) {
            throw new BotCheckUnavailable('Turnstile did not answer.', previous: $e);
        }

        if ($response->serverError()) {
            throw new BotCheckUnavailable("Turnstile answered {$response->status()}.");
        }

        $tokenAction = $response->json('action');
        $success = $response->json('success') === true;
        if ($success && $tokenAction === $action) {
            return true;
        }

        $codes = $response->json('error-codes');
        Log::info('Turnstile refused a token.', [
            'error_codes' => is_array($codes) ? array_values(array_filter($codes, 'is_string')) : [],
            'expected_action' => $action,
            'token_action' => is_string($tokenAction) ? mb_substr($tokenAction, 0, 64) : null,
            'success' => $success,
        ]);

        return false;
    }
}
