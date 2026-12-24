<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Shopify;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Shopify\ShopifyCallFailed;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\Shopify\ShopifyApp;
use Modules\Commerce\Domain\Shopify\TokenGrant;

/**
 * The GraphQL Admin API (no REST), plus the token endpoint (OAuth code, token exchange, refresh). Every call goes to a validated
 * *.myshopify.com host (ShopDomain), with a timeout, through the per-shop cost throttle.
 */
final class ShopifyAdminClient
{
    /** StoreCallFailed::$reason: Shopify won't renew this refresh token (the app was removed, or 90 idle days). */
    public const string REFRESH_REFUSED = 'refresh-refused';

    /** StoreCallFailed::$reason: Shopify refused the app or the server, not the store's token. */
    public const string REFUSED = 'store-error';

    public function __construct(private readonly CostThrottle $throttle) {}

    /** System Lab shops (ADR 0014) don't exist at Shopify: nothing about them ever leaves the server. */
    private static function refuseLab(ShopDomain $shop): void
    {
        if ($shop->isLab()) {
            throw new StoreCallFailed('System Lab shop: never sent to Shopify.', null, true);
        }
    }

    /**
     * Runs a query or mutation and returns its `data`.
     *
     * @param  array<string, mixed>  $variables
     * @param  int  $expectedCost  a guess at the query's cost, for the throttle (Shopify reports the real one)
     * @return array<string, mixed>
     */
    public function graphql(ShopDomain $shop, string $token, string $query, array $variables = [], int $expectedCost = 50): array
    {
        self::refuseLab($shop);
        $this->throttle->reserve($shop->value, $expectedCost);

        $version = (string) config('commerce.shopify.api_version');
        $response = $this->send(fn () => Http::withHeaders(['X-Shopify-Access-Token' => $token])
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('commerce.shopify.timeout', 15))
            ->post("https://{$shop->value}/admin/api/{$version}/graphql.json", $variables === [] ? ['query' => $query] : ['query' => $query, 'variables' => $variables]));

        $body = $response->json();
        $body = is_array($body) ? $body : [];

        $status = data_get($body, 'extensions.cost.throttleStatus');
        if (is_array($status)) {
            $this->throttle->record($shop->value, $status);
        }

        foreach ((array) ($body['errors'] ?? []) as $error) {
            if (is_array($error) && data_get($error, 'extensions.code') === 'THROTTLED') {
                throw ShopifyCallFailed::throttled($this->throttle->secondsUntil($shop->value, $expectedCost));
            }
        }

        if (! empty($body['errors'])) {
            $messages = array_map(fn (mixed $e): string => is_array($e) ? (string) ($e['message'] ?? 'error') : (string) $e, (array) $body['errors']);

            throw new ShopifyCallFailed('Shopify GraphQL error: '.Str::limit(implode('; ', $messages), 500));
        }

        $data = $body['data'] ?? null;
        if (! is_array($data)) {
            throw new ShopifyCallFailed('Shopify returned no data.');
        }

        return $data;
    }

    /** Trades the OAuth code for an offline access token (expiring, unless `SHOPIFY_EXPIRING_TOKENS` is off). */
    public function exchangeCode(ShopDomain $shop, ShopifyApp $app, string $code): TokenGrant
    {
        return $this->tokenEndpoint($shop, $app, ['code' => $code, ...(config('commerce.shopify.expiring_tokens') ? ['expiring' => 1] : [])]);
    }

    /**
     * Token exchange: an embedded page's ID token (verified before this) for an expiring offline token, with no redirect.
     * https://shopify.dev/docs/apps/build/authentication-authorization/implement-token-exchange
     */
    public function exchangeIdToken(ShopDomain $shop, ShopifyApp $app, #[\SensitiveParameter] string $idToken): TokenGrant
    {
        return $this->tokenEndpoint($shop, $app, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
            'subject_token' => $idToken,
            'subject_token_type' => 'urn:ietf:params:oauth:token-type:id_token',
            'requested_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token',
            'expiring' => 1,
        ]);
    }

    /** A new token pair for an expiring one. `unauthorized` (REFRESH_REFUSED) when the refresh token no longer works: final. */
    public function refreshToken(ShopDomain $shop, ShopifyApp $app, #[\SensitiveParameter] string $refreshToken): TokenGrant
    {
        return $this->tokenEndpoint($shop, $app, ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
    }

    /** @param array<string, string|int> $grant */
    private function tokenEndpoint(ShopDomain $shop, ShopifyApp $app, #[\SensitiveParameter] array $grant): TokenGrant
    {
        self::refuseLab($shop);
        $response = $this->send(fn () => Http::acceptJson()
            ->asJson()
            ->timeout((int) config('commerce.shopify.timeout', 15))
            ->post("https://{$shop->value}/admin/oauth/access_token", [
                'client_id' => $app->clientId,
                'client_secret' => $app->secret(),
                ...$grant,
            ]));

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new ShopifyCallFailed('Shopify did not return an access token.');
        }
        $refresh = $response->json('refresh_token');
        $at = fn (string $key): ?int => is_numeric($response->json($key)) ? now()->getTimestamp() + (int) $response->json($key) : null;

        return new TokenGrant(
            $token,
            (string) $response->json('scope', ''),
            is_string($refresh) && $refresh !== '' ? $refresh : null,
            $at('expires_in'),
            $at('refresh_token_expires_in'),
        );
    }

    /** @param callable(): Response $call */
    private function send(callable $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new ShopifyCallFailed('Shopify unreachable: '.$e->getMessage(), 30);
        }

        if ($response->status() === 401) {
            $error = $response->json('error'); // the token endpoint's; the Admin API answers `errors`
            if ($error === null || $error === 'invalid_grant') {
                throw new ShopifyCallFailed('Shopify refused the token (HTTP 401).', null, true, $error === null ? null : self::REFRESH_REFUSED);
            }

            throw new ShopifyCallFailed('Shopify refused the app (HTTP 401): '.Str::limit(is_string($error) ? $error : 'error', 100), null, false, self::REFUSED);
        }
        // Not the seller's doing, and the token still works: the server's address isn't in the app's network policy, a
        // scope is missing, or the app must use tokens that expire. https://shopify.dev/docs/apps/build/dev-dashboard/ip-allowlist
        if ($response->status() === 403) {
            throw new ShopifyCallFailed('Shopify refused the request (HTTP 403): '.Str::limit(strip_tags($response->body()), 300), null, false, self::REFUSED);
        }
        if ($response->status() === 429 || $response->serverError()) {
            $after = (int) ($response->header('Retry-After') ?: 0);

            throw new ShopifyCallFailed('Shopify unavailable (HTTP '.$response->status().').', $after > 0 ? min(600, $after) : 30);
        }
        if ($response->failed()) {
            throw new ShopifyCallFailed('Shopify request failed (HTTP '.$response->status().'): '.Str::limit($response->body(), 300), null, false, $response->status() === 400 ? 'bad-request' : null);
        }

        return $response;
    }
}
