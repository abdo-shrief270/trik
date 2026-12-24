<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Infrastructure\Providers\MetaAppGraph;
use SensitiveParameter;

/**
 * Asks Meta about the details of a seller's own app before anything is saved. Each refusal has its own code, for one
 * sentence and one fix in the app; none repeats a value or Meta's own message.
 *
 *  1. the app id and secret belong together;
 *  2. the token is this app's, valid, not the two-hour or one-day kind, and has both WhatsApp permissions;
 *  3. it reaches the WhatsApp Business Account, and the number is one of that account's (so nobody can claim an account or
 *     a number that isn't theirs);
 *  4. the number is registered for the Cloud API; if Meta says it isn't, Trik registers it with the PIN the seller gives.
 */
final class OwnAppChecks
{
    public const array PERMISSIONS = ['whatsapp_business_messaging', 'whatsapp_business_management'];

    /** All of the checks together (Octane stops a request at 30 s, and saving comes after). */
    private const float BUDGET_SECONDS = 10.0;

    private const int MAX_PAGES = 5;

    public function __construct(private readonly MetaAppGraph $graph) {}

    /** @return array{display_phone_number: string|null, token_expires_at: CarbonImmutable|null} */
    public function run(string $appId, #[SensitiveParameter] string $secret, #[SensitiveParameter] string $token, string $wabaId, string $phoneNumberId, #[SensitiveParameter] ?string $pin = null): array
    {
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $app = MetaAppGraph::appToken($appId, $secret);
        $ask = function (string $refused, string $path, string $with, array $data = []) use ($secret, $deadline): array {
            try {
                return $this->graph->call('get', $path, $with, $secret, $deadline, $data);
            } catch (ProviderRequestFailed $e) {
                throw $e->retryable ? self::unavailable() : self::refuse($refused);
            }
        };

        $ask('own-app-secret-wrong', '/'.$appId, $app, ['fields' => 'id']);

        $debug = (array) ($ask('own-app-token-other-app', '/debug_token', $app, ['input_token' => $token])['data'] ?? []);
        if (($debug['is_valid'] ?? false) !== true) {
            throw self::refuse('own-app-token-invalid');
        }
        if ((string) (is_scalar($debug['app_id'] ?? null) ? $debug['app_id'] : '') !== $appId) {
            throw self::refuse('own-app-token-other-app');
        }
        $ends = is_numeric($debug['expires_at'] ?? null) ? (int) $debug['expires_at'] : 0;
        if ($ends > 0 && $ends < now()->addDays(2)->getTimestamp()) {
            throw self::refuse('own-app-token-temporary');
        }
        $missing = array_values(array_diff(self::PERMISSIONS, array_filter((array) ($debug['scopes'] ?? []), is_string(...))));
        if ($missing !== []) {
            throw self::refuse('own-app-token-permissions', ['missing' => $missing]);
        }

        $number = $this->numberIn($wabaId, $phoneNumberId, fn (array $data): array => $ask('own-app-account-not-found', '/'.$wabaId.'/phone_numbers', $token, $data));
        $this->registered($phoneNumberId, $token, $secret, $pin, $deadline);

        $display = $number['display_phone_number'] ?? null;

        return [
            'display_phone_number' => is_scalar($display) ? (string) $display : null,
            'token_expires_at' => $ends > 0 ? CarbonImmutable::createFromTimestamp($ends) : null,
        ];
    }

    public static function unavailable(): Problem
    {
        return new Problem(503, 'own-app-meta-unavailable', 'Service Unavailable', 'Meta did not answer. Nothing was saved. Try again in a moment.', [], ['Retry-After' => '30']);
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function numberIn(string $wabaId, string $phoneNumberId, callable $page): array
    {
        $after = null;
        for ($i = 0; $i < self::MAX_PAGES; $i++) {
            $body = $page(array_filter(['fields' => 'id,display_phone_number', 'limit' => 100, 'after' => $after]));
            foreach ((array) ($body['data'] ?? []) as $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === $phoneNumberId) {
                    return $row;
                }
            }
            $after = data_get($body, 'paging.cursors.after');
            if (data_get($body, 'paging.next') === null || ! is_string($after) || $after === '') {
                break;
            }
        }

        throw self::refuse('own-app-number-not-in-account');
    }

    /**
     * Meta's current reference doesn't list `platform_type`, though its API has it: when Meta won't say, the number isn't
     * held up (sending then answers 133010 and the health card shows it).
     */
    private function registered(string $phoneNumberId, #[SensitiveParameter] string $token, #[SensitiveParameter] string $secret, #[SensitiveParameter] ?string $pin, float $deadline): void
    {
        try {
            $on = $this->graph->call('get', '/'.$phoneNumberId, $token, $secret, $deadline, ['fields' => 'platform_type'])['platform_type'] ?? null;
        } catch (ProviderRequestFailed $e) {
            if ($e->retryable) {
                throw self::unavailable();
            }

            return;
        }
        if (! is_string($on) || $on === '' || $on === 'CLOUD_API') {
            return;
        }
        if ($pin === null) {
            throw self::refuse('own-app-number-not-registered');
        }
        try {
            $this->graph->call('post', '/'.$phoneNumberId.'/register', $token, $secret, $deadline, ['messaging_product' => 'whatsapp', 'pin' => $pin]);
        } catch (ProviderRequestFailed $e) {
            throw match (true) {
                $e->providerCode === '133005' => self::refuse('own-app-pin-wrong'),
                $e->providerCode === '133006' => self::refuse('own-app-number-not-verified'),
                in_array($e->providerCode, ['133008', '133009', '133015', '133016'], true) => self::refuse('own-app-pin-wait'),
                $e->retryable => self::unavailable(),
                default => self::refuse('own-app-register-failed'),
            };
        }
    }

    /** @param array<string, mixed> $extra */
    private static function refuse(string $code, array $extra = []): Problem
    {
        return Problem::unprocessable($code, match ($code) {
            'own-app-secret-wrong' => 'Meta does not accept this app id with this app secret.',
            'own-app-token-other-app' => 'This access token was made for another Meta app.',
            'own-app-token-invalid' => 'This access token does not work: it ended or was removed.',
            'own-app-token-temporary' => 'This is a temporary access token. Make a permanent one with a system user.',
            'own-app-token-permissions' => 'This access token misses a WhatsApp permission.',
            'own-app-account-not-found' => 'This access token does not reach this WhatsApp Business Account.',
            'own-app-number-not-in-account' => 'This phone number id is not in this WhatsApp Business Account.',
            'own-app-number-not-registered' => 'This number is not registered for the Cloud API yet. Give a six-digit PIN and Trik registers it.',
            'own-app-pin-wrong' => 'The number already has another two-step verification PIN.',
            'own-app-number-not-verified' => 'The number was not verified in WhatsApp Manager yet.',
            'own-app-pin-wait' => 'Meta wants a pause after too many tries. Try again later.',
            default => 'Meta did not register the number.',
        }, $extra);
    }
}
