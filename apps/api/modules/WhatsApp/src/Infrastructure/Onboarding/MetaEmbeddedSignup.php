<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Onboarding;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Modules\WhatsApp\Application\Contracts\OnboardingProvider;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Onboarding\OnboardedNumber;
use Modules\WhatsApp\Domain\Onboarding\OnboardingFailed;
use Modules\WhatsApp\Domain\Onboarding\OnboardingFailure;
use Modules\WhatsApp\Domain\Onboarding\OnboardingLaunch;
use Modules\WhatsApp\Domain\Provider;

/**
 * Meta Embedded Signup through Trik's own Meta app (Tech Provider, #336; ADR 0009's later path). The browser runs
 * FB.login with the app's Embedded Signup configuration; Meta's session info message gives the WABA id and phone number
 * id, and the login gives a code. Trik then, with the app secret:
 *  1. exchanges the code for the business token, the app secret in a POST form body (never in a URL; invalid or used:
 *     `onboarding-token-invalid`);
 *  2. checks the phone number id is one of that WABA's numbers, with that token (forged ids: `onboarding-rejected`);
 *  3. subscribes the app to the WABA's webhooks;
 *  4. registers the number for the Cloud API with a new two-step PIN (kept with the token, encrypted).
 * Needs META_APP_ID, META_APP_SECRET and META_ES_CONFIG_ID.
 */
final class MetaEmbeddedSignup implements OnboardingProvider
{
    /** Meta codes for a number that is on WhatsApp somewhere else or locked by another PIN. */
    private const array NUMBER_ELSEWHERE = ['133005', '133006', '133008', '133009', '133015', '2388001'];

    public function __construct(private readonly HttpFactory $http) {}

    public function provider(): Provider
    {
        return Provider::MetaCloud;
    }

    public function configured(): bool
    {
        return $this->appId() !== '' && (string) config('whatsapp.providers.meta_cloud.app_secret') !== '' && $this->configId() !== '';
    }

    public function start(string $state, string $returnUrl): OnboardingLaunch
    {
        return new OnboardingLaunch('embedded_signup', null, [
            'app_id' => $this->appId(),
            'config_id' => $this->configId(),
            'graph_version' => (string) config('whatsapp.providers.meta_cloud.graph_version', 'v24.0'),
            'state' => $state,
            'response_type' => 'code',
            'override_default_response_type' => true,
            'extras' => ['sessionInfoVersion' => '3', 'setup' => (object) []],
        ]);
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:2048'],
            'waba_id' => ['required', 'string', 'regex:/^\d{5,25}$/'],
            'phone_number_id' => ['required', 'string', 'regex:/^\d{5,25}$/'],
        ];
    }

    public function claimedExternalId(array $input): ?string
    {
        return isset($input['phone_number_id']) ? (string) $input['phone_number_id'] : null;
    }

    public function complete(array $input): OnboardedNumber
    {
        $waba = (string) $input['waba_id'];
        $phone = (string) $input['phone_number_id'];

        // the secret goes in a POST body, never a URL (URLs end up in proxy and error logs, and in exception messages)
        $token = $this->graph('form', '/oauth/access_token', null, [
            'client_id' => $this->appId(),
            'client_secret' => (string) config('whatsapp.providers.meta_cloud.app_secret'),
            'code' => (string) $input['code'],
        ], OnboardingFailure::TokenInvalid)['access_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new OnboardingFailed(OnboardingFailure::TokenInvalid);
        }

        $numbers = $this->graph('get', '/'.$waba.'/phone_numbers', $token, ['fields' => 'id,display_phone_number', 'limit' => 100], OnboardingFailure::Rejected);
        $match = collect((array) ($numbers['data'] ?? []))->first(fn (mixed $n): bool => is_array($n) && (string) ($n['id'] ?? '') === $phone);
        if (! is_array($match)) {
            throw new OnboardingFailed(OnboardingFailure::Rejected, 'The phone number is not part of this WhatsApp Business Account.');
        }

        $this->graph('post', '/'.$waba.'/subscribed_apps', $token, [], OnboardingFailure::Rejected);
        $pin = (string) random_int(100_000, 999_999);
        $this->graph('post', '/'.$phone.'/register', $token, ['messaging_product' => 'whatsapp', 'pin' => $pin], OnboardingFailure::Rejected);

        $display = $match['display_phone_number'] ?? null;

        return new OnboardedNumber($phone, $waba, is_scalar($display) ? (string) $display : null, ['access_token' => $token, 'pin' => $pin]);
    }

    /**
     * @param  'get'|'post'|'form'  $method  form: a POST with a form body (the code exchange: its secret stays out of the URL)
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function graph(string $method, string $path, ?string $token, array $data, OnboardingFailure $onRefusal): array
    {
        $base = rtrim((string) config('whatsapp.providers.meta_cloud.graph_url', 'https://graph.facebook.com'), '/')
            .'/'.config('whatsapp.providers.meta_cloud.graph_version', 'v24.0');
        $client = $this->http->baseUrl($base)->acceptJson()->timeout(15)->connectTimeout(5);
        if ($token !== null) {
            $client = $client->withToken($token);
        }
        try {
            /** @var Response $response */
            $response = match ($method) {
                'get' => $client->get($path, $data),
                'form' => $client->asForm()->post($path, $data),
                'post' => $client->asJson()->post($path, $data),
            };
        } catch (ConnectionException $e) {
            throw new ProviderRequestFailed('Could not reach Meta: '.$e->getMessage(), retryable: true, previous: $e);
        }
        if ($response->successful()) {
            $json = $response->json();

            return is_array($json) ? $json : [];
        }

        $code = $response->json('error.code');
        $code = is_scalar($code) ? (string) $code : null;
        $message = $response->json('error.message');
        $message = is_string($message) ? $message : 'HTTP '.$response->status();
        if ($response->status() === 429 || $response->serverError()) {
            throw new ProviderRequestFailed('Meta: '.$message, retryable: true, httpStatus: $response->status(), providerCode: $code);
        }
        if (in_array($code, self::NUMBER_ELSEWHERE, true)) {
            throw new OnboardingFailed(OnboardingFailure::NumberRegisteredElsewhere, $message);
        }
        // 190: invalid or expired token; 100 on the code exchange: the code is invalid or used
        throw new OnboardingFailed($code === '190' ? OnboardingFailure::TokenInvalid : $onRefusal, $message);
    }

    private function appId(): string
    {
        return (string) config('whatsapp.providers.meta_cloud.app_id', '');
    }

    private function configId(): string
    {
        return (string) config('whatsapp.providers.meta_cloud.embedded_signup_config_id', '');
    }
}
