<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use SensitiveParameter;

/**
 * Graph API calls with a seller's own app: every one carries `appsecret_proof` (an app can require it), and nothing Meta
 * or the network says is repeated: their messages can quote the token ("Malformed access token …") or the address with
 * the token in it. A failure is Meta's code and status only.
 */
final class MetaAppGraph
{
    /** Meta's codes for "too many calls" and "try again", which say nothing about the details given. */
    private const array TRY_AGAIN = ['1', '2', '4', '17', '32', '341', '613', '80007', '80008'];

    public function __construct(private readonly HttpFactory $http) {}

    /** The token that speaks for the app itself (https://developers.facebook.com/docs/facebook-login/guides/access-tokens). */
    public static function appToken(string $appId, #[SensitiveParameter] string $appSecret): string
    {
        return $appId.'|'.$appSecret;
    }

    /** https://developers.facebook.com/docs/graph-api/guides/secure-requests */
    public static function proof(#[SensitiveParameter] string $token, #[SensitiveParameter] string $appSecret): string
    {
        return hash_hmac('sha256', $token, $appSecret);
    }

    /**
     * @param  'get'|'post'  $method
     * @param  array<string, mixed>  $data  query (get) or JSON body (post)
     * @param  float  $deadline  microtime(true) after which nothing more is asked
     * @return array<string, mixed>
     *
     * @throws ProviderRequestFailed retryable: Meta is down, slow or throttling
     */
    public function call(string $method, string $path, #[SensitiveParameter] string $token, #[SensitiveParameter] string $appSecret, float $deadline, array $data = []): array
    {
        $left = $deadline - microtime(true);
        if ($left < 0.2) {
            throw new ProviderRequestFailed('Meta did not answer in time.', retryable: true);
        }
        $base = rtrim((string) config('whatsapp.providers.meta_cloud.graph_url', 'https://graph.facebook.com'), '/')
            .'/'.config('whatsapp.providers.meta_cloud.graph_version', 'v24.0');
        $client = $this->http->baseUrl($base)->acceptJson()->asJson()->withToken($token)
            ->timeout(min(8.0, $left))->connectTimeout(min(3.0, $left));
        $proof = ['appsecret_proof' => self::proof($token, $appSecret)];

        try {
            $response = $method === 'get' ? $client->get($path, [...$data, ...$proof]) : $client->post($path, [...$data, ...$proof]);
        } catch (ConnectionException) {
            throw new ProviderRequestFailed('Could not reach Meta.', retryable: true); // the original names the full URL
        }
        if ($response->successful()) {
            $json = $response->json();

            return is_array($json) ? $json : [];
        }
        $code = $response->json('error.code');
        $code = is_scalar($code) ? (string) $code : null;

        throw new ProviderRequestFailed(
            'Meta answered '.$response->status().($code === null ? '' : ' (code '.$code.')').'.',
            retryable: $response->status() === 429 || $response->serverError() || in_array($code, self::TRY_AGAIN, true),
            httpStatus: $response->status(),
            providerCode: $code,
        );
    }
}
