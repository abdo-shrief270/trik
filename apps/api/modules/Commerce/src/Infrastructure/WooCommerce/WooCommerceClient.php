<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\WooCommerce;

use App\Support\Http\ResponseLimit;
use App\Support\Http\ResponseTooLarge;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Commerce\Application\StoreCallBudget;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * WooCommerce REST API v3 at the seller's own address (#118). Every call goes through SafeUrl (https, public addresses
 * only, pinned to the checked address, redirects not followed): the address is something a seller typed. Basic auth
 * with the store's consumer key and secret (over https only, as WooCommerce expects). A per-store budget of calls a
 * minute keeps shared hosting from being overloaded.
 */
final class WooCommerceClient
{
    public function __construct(private readonly SafeUrl $safe, private readonly SandboxWorkspaces $sandbox) {}

    /**
     * @param  array<string, mixed>  $query
     * @return array{body: mixed, total_pages: int|null}
     */
    public function get(Store $store, string $path, array $query = []): array
    {
        $response = $this->send($store, 'GET', $path, ['query' => $query]);
        $pages = $response->header('X-WP-TotalPages');

        return ['body' => $response->json(), 'total_pages' => $pages === '' ? null : (int) $pages];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(Store $store, string $path, array $body): array
    {
        $json = $this->send($store, 'POST', $path, ['json' => $body])->json();

        return is_array($json) ? $json : [];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function put(Store $store, string $path, array $body): array
    {
        $json = $this->send($store, 'PUT', $path, ['json' => $body])->json();

        return is_array($json) ? $json : [];
    }

    public function delete(Store $store, string $path): void
    {
        $this->send($store, 'DELETE', $path, ['query' => ['force' => 'true']], allow404: true);
    }

    /** @param array<string, mixed> $options */
    private function send(Store $store, string $method, string $path, array $options, bool $allow404 = false): Response
    {
        if ($this->sandbox->is($store->workspace_id)) {
            throw new StoreCallFailed('System Lab store: never sent to WooCommerce.', null, false, 'store-error');
        }
        $credentials = json_decode((string) $store->access_token, true);
        $base = (string) ($store->config['url'] ?? '');
        if (! is_array($credentials) || ! is_string($credentials['key'] ?? null) || ! is_string($credentials['secret'] ?? null) || $base === '') {
            throw new StoreCallFailed('The store has no WooCommerce keys.', null, true, 'credentials-rejected');
        }

        StoreCallBudget::take('woocommerce', $store->id, (int) config('commerce.woocommerce.calls_per_minute', 60));

        $url = rtrim($base, '/').config('commerce.woocommerce.api_path', '/wp-json/wc/v3').'/'.ltrim($path, '/');
        $http = Http::withBasicAuth($credentials['key'], $credentials['secret'])
            ->acceptJson()
            ->withUserAgent('Trik/1.0 (+https://trik.chat)')
            ->timeout((int) config('commerce.woocommerce.timeout', 20));

        // a site's answer is capped (5 MB by default): a page of orders is far smaller; more is a broken or hostile site
        $limit = new ResponseLimit((int) config('commerce.woocommerce.max_response_bytes', 5 * 1024 * 1024));
        try {
            $response = $limit->send($http, fn (PendingRequest $h): Response => $this->safe->send($h, $method, $url, $options));
        } catch (ResponseTooLarge $e) {
            throw new StoreCallFailed('WooCommerce answered with too much data: '.$e->getMessage(), null, false, 'response-too-large');
        } catch (UnsafeUrl $e) {
            throw new StoreCallFailed('The store address is not allowed: '.$e->getMessage(), null, false, 'unsafe-url');
        } catch (ConnectionException $e) {
            throw new StoreCallFailed('WooCommerce unreachable: '.Str::limit($e->getMessage(), 200), 60, false, 'store-unreachable');
        }

        $status = $response->status();
        if ($response->redirect()) {
            throw new StoreCallFailed('The store answered with a redirect (HTTP '.$status.'): check its address.', null, false, 'store-redirected');
        }
        if (in_array($status, [401, 403], true)) {
            // WooCommerce answers 401 for a wrong or deleted key, 403 for a read-only key on a write
            $code = (string) data_get($response->json(), 'code', '');
            if ($status === 403 && $code !== 'woocommerce_rest_authentication_error') {
                throw new StoreCallFailed('WooCommerce refused (HTTP 403 '.$code.'): the key needs Read/Write.', null, false, 'permission-missing');
            }
            throw new StoreCallFailed('WooCommerce refused the key (HTTP '.$status.').', null, true, 'credentials-rejected');
        }
        if ($status === 429) {
            throw new StoreCallFailed('WooCommerce is rate limiting Trik.', max(30, (int) $response->header('Retry-After')), false, 'rate-limited');
        }
        if ($response->serverError()) {
            throw new StoreCallFailed('WooCommerce unavailable (HTTP '.$status.').', 60, false, 'store-unreachable');
        }
        if ($response->failed() && ! ($allow404 && $status === 404)) {
            throw new StoreCallFailed('WooCommerce request failed (HTTP '.$status.'): '.Str::limit(strip_tags($response->body()), 200), null, false, 'store-error');
        }

        return $response;
    }
}
