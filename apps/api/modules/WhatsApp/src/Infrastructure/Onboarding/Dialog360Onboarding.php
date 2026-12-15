<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Onboarding;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Modules\WhatsApp\Application\Contracts\OnboardingProvider;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Onboarding\OnboardedNumber;
use Modules\WhatsApp\Domain\Onboarding\OnboardingFailed;
use Modules\WhatsApp\Domain\Onboarding\OnboardingFailure;
use Modules\WhatsApp\Domain\Onboarding\OnboardingLaunch;
use Modules\WhatsApp\Domain\Provider;

/**
 * 360dialog Integrated Onboarding (the partner's "Connect" button, #330). The browser opens 360dialog's permission page
 * for Trik's partner app; the seller signs in with Meta, picks or adds the number and grants access; 360dialog sends the
 * browser back to Trik's return URL with `client` and `channels`. Trik then asks the Partner API, with its partner key:
 *  1. the channel, which must belong to that client (a channel id typed in by hand can't take another seller's number);
 *  2. a new API key for the channel (the number's credential, stored encrypted).
 * ConnectNumber then sets the channel's webhook to Trik with a per-number secret.
 *
 * Paths follow 360dialog's Partner API v2 docs; check them against a sandbox partner key once the partner agreement
 * (#328) is signed (owner step). Needs D360_PARTNER_ID and D360_PARTNER_API_KEY.
 */
final class Dialog360Onboarding implements OnboardingProvider
{
    private const string ID = '/^[A-Za-z0-9_-]{1,64}$/';

    public function __construct(private readonly HttpFactory $http) {}

    public function provider(): Provider
    {
        return Provider::Dialog360;
    }

    public function configured(): bool
    {
        return $this->partnerId() !== '' && (string) config('whatsapp.providers.360dialog.partner_api_key') !== '';
    }

    public function start(string $state, string $returnUrl): OnboardingLaunch
    {
        // the state rides on the return URL (360dialog sends the browser back to it as it is, plus client and channels)
        $redirect = $returnUrl.(str_contains($returnUrl, '?') ? '&' : '?').'state='.rawurlencode($state);
        $hub = rtrim((string) config('whatsapp.providers.360dialog.hub_url', 'https://hub.360dialog.com'), '/');

        return new OnboardingLaunch('redirect', $hub.'/dashboard/app/'.rawurlencode($this->partnerId()).'/permissions?'.http_build_query(['redirect_url' => $redirect]));
    }

    public function rules(): array
    {
        return [
            'client_id' => ['required', 'string', 'regex:'.self::ID],
            'channel_id' => ['required', 'string', 'regex:'.self::ID],
        ];
    }

    public function claimedExternalId(array $input): ?string
    {
        return isset($input['channel_id']) ? (string) $input['channel_id'] : null;
    }

    public function complete(array $input): OnboardedNumber
    {
        $client = (string) $input['client_id'];
        $channel = (string) $input['channel_id'];

        $found = $this->call(fn (PendingRequest $r): Response => $r->get('/partners/'.rawurlencode($this->partnerId()).'/channels', [
            'filters' => json_encode(['id' => $channel], JSON_THROW_ON_ERROR),
        ]));
        $row = collect((array) ($found['partner_channels'] ?? []))->first(fn (mixed $c): bool => is_array($c) && ($c['id'] ?? null) === $channel);
        if (! is_array($row) || (string) data_get($row, 'client.id', $row['client_id'] ?? '') !== $client) {
            throw new OnboardingFailed(OnboardingFailure::Rejected, 'The channel does not belong to this signup.');
        }
        if (in_array(strtolower((string) data_get($row, 'status', '')), ['canceled', 'cancelled', 'archived'], true)) {
            throw new OnboardingFailed(OnboardingFailure::Cancelled);
        }

        $key = $this->call(fn (PendingRequest $r): Response => $r->post('/partners/'.rawurlencode($this->partnerId()).'/channels/'.rawurlencode($channel).'/api_keys'));
        $apiKey = $key['api_key'] ?? null;
        if (! is_string($apiKey) || $apiKey === '') {
            throw new ProviderRequestFailed('360dialog returned no API key.', retryable: true);
        }

        $waba = data_get($row, 'waba_account.id');
        $phone = data_get($row, 'setup_info.phone_number') ?? data_get($row, 'phone_number');

        return new OnboardedNumber($channel, is_scalar($waba) ? (string) $waba : null, is_scalar($phone) ? (string) $phone : null, ['api_key' => $apiKey]);
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     * @return array<string, mixed>
     */
    private function call(callable $send): array
    {
        $base = rtrim((string) config('whatsapp.providers.360dialog.partner_api_url', 'https://hub.360dialog.io/api/v2'), '/');
        try {
            $response = $send($this->http->baseUrl($base)->acceptJson()->asJson()->timeout(15)->connectTimeout(5)
                ->withHeaders(['x-api-key' => (string) config('whatsapp.providers.360dialog.partner_api_key')]));
        } catch (ConnectionException $e) {
            throw new ProviderRequestFailed('Could not reach 360dialog: '.$e->getMessage(), retryable: true, previous: $e);
        }
        if ($response->status() === 404) {
            throw new OnboardingFailed(OnboardingFailure::Rejected, '360dialog does not know this channel.');
        }
        if ($response->status() === 409) {
            throw new OnboardingFailed(OnboardingFailure::NumberRegisteredElsewhere);
        }
        if ($response->failed()) {
            $message = $response->json('meta.developer_message') ?? $response->json('error.message') ?? 'HTTP '.$response->status();

            throw new ProviderRequestFailed('360dialog: '.(is_string($message) ? $message : 'HTTP '.$response->status()), $response->status() === 429 || $response->serverError(), $response->status());
        }
        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private function partnerId(): string
    {
        return (string) config('whatsapp.providers.360dialog.partner_id', '');
    }
}
