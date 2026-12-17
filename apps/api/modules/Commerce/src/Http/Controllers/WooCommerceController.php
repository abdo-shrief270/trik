<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Controllers;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Http\UnsafeUrl;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Commerce\Application\AcceptStoreWebhook;
use Modules\Commerce\Application\Consent\BrowserBinding;
use Modules\Commerce\Application\Jobs\SetUpWooCommerceStore;
use Modules\Commerce\Application\Shopify\InstallFailed;
use Modules\Commerce\Application\StorePresenter;
use Modules\Commerce\Application\WooCommerce\WooCommerceConnect;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Http\ConsentErrorPage;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\StoreRouter;
use Symfony\Component\HttpFoundation\Response;

/**
 * WooCommerce (#118).
 *  - POST /v1/commerce/woocommerce/connect     site + REST API keys (member, commerce.stores.manage)
 *  - POST /v1/commerce/woocommerce/authorize   WooCommerce's approval page for the site
 *  - POST /webhooks/woocommerce/keys/{token}   WooCommerce posts the approved keys (kept encrypted until the return)
 *  - GET  /webhooks/woocommerce/return         WooCommerce sends the browser back: connects, in the starting browser only
 *  - POST /webhooks/woocommerce/{hook}         order / customer / product webhooks, routed by the URL token and checked
 *                                              with X-WC-Webhook-Signature (base64 HMAC-SHA256 of the raw body)
 */
final class WooCommerceController
{
    public const FAILURES_PER_MINUTE = 60;

    public function __construct(private readonly StorePresenter $presenter) {}

    public function connect(Request $request, WooCommerceConnect $connect): JsonResponse
    {
        $data = $request->validate([
            'url' => ['required', 'string', 'max:255'],
            'consumer_key' => ['required', 'string', 'regex:/^ck_[a-f0-9]{40}$/'],
            'consumer_secret' => ['required', 'string', 'regex:/^cs_[a-f0-9]{40}$/'],
        ]);
        $site = $this->site($connect, $data['url']);

        try {
            $store = $connect->connect($site, (string) $request->user()?->getAuthIdentifier(), $data['consumer_key'], $data['consumer_secret']);
        } catch (InstallFailed) {
            throw Problem::conflict('store-connected-elsewhere', 'This store is connected to another Trik workspace.');
        }

        return response()->json(['data' => $this->presenter->present($store)], 202);
    }

    public function authorize(Request $request, WooCommerceConnect $connect, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:255']]);
        $site = $this->site($connect, $data['url']);

        // the approval is bound to this browser: WooCommerce's return to Trik refuses without the cookie (#564 review)
        [$hash, $cookie] = BrowserBinding::issue(BrowserBinding::WOOCOMMERCE, WooCommerceConnect::maxAge());

        return response()->json(['data' => ['authorize_url' => $connect->authorizeUrl($tenant->require(), (string) $request->user()?->getAuthIdentifier(), $site, $hash)]])
            ->withCookie($cookie);
    }

    public function keys(Request $request, string $token, WooCommerceConnect $connect): JsonResponse
    {
        $this->refuseIfFlooding($request);
        try {
            $connect->receiveKeys($token, $request->json()->all());
        } catch (InstallFailed $e) {
            RateLimiter::hit($this->failureKey($request), 60);

            throw match ($e->reason) {
                'expired' => Problem::notFound('install-not-found', 'Unknown or expired approval link.'),
                'forbidden' => Problem::forbidden('forbidden', 'The member who started this can no longer connect stores.'),
                'store-connected-elsewhere' => Problem::conflict('store-connected-elsewhere', 'This store is connected to another Trik workspace.'),
                default => Problem::unprocessable('invalid-callback', 'Expected {consumer_key, consumer_secret, user_id} with read_write permissions.'),
            };
        }

        return response()->json(['ok' => true]);
    }

    /** WooCommerce sends the approving browser back: ?success=1|0&user_id=<token>. */
    public function back(Request $request, WooCommerceConnect $connect): Response
    {
        $web = rtrim((string) config('app.frontend_url'), '/').'/settings/stores?';
        $token = $request->query('user_id');
        try {
            $store = $connect->finishReturn(is_string($token) ? $token : '', $request->query('success') === '1', BrowserBinding::nonce($request, BrowserBinding::WOOCOMMERCE));
        } catch (InstallFailed $e) {
            if ($e->reason === 'browser-mismatch') {
                return ConsentErrorPage::response(BrowserBinding::WOOCOMMERCE);
            }

            return redirect()->away($web.http_build_query(['woocommerce_error' => $e->reason]))->withCookie(BrowserBinding::forget(BrowserBinding::WOOCOMMERCE));
        }

        return redirect()->away($web.http_build_query(['woocommerce' => 'connected', 'store' => $store->id]))->withCookie(BrowserBinding::forget(BrowserBinding::WOOCOMMERCE));
    }

    public function webhook(Request $request, string $hook, StoreRouter $router, TenantContext $context, AcceptStoreWebhook $accept): JsonResponse
    {
        $this->refuseIfFlooding($request);

        $route = $router->byWebhookToken($hook);
        if ($route === null) {
            RateLimiter::hit($this->failureKey($request), 60);

            throw Problem::notFound('unknown-webhook', 'Unknown webhook.');
        }

        $body = $request->getContent();
        // WooCommerce pings a new webhook with a form body "webhook_id=<n>": acknowledge it, store nothing
        if (preg_match('/^webhook_id=\d{1,12}$/', $body) === 1) {
            return response()->json(['ok' => true]);
        }

        return $context->run($route['workspace_id'], function () use ($request, $route, $body, $accept): JsonResponse {
            $store = Store::query()->find($route['store_id']);
            if ($store === null || $store->platform !== Platform::WooCommerce) {
                throw Problem::notFound('unknown-webhook', 'Unknown webhook.');
            }
            try {
                $secret = (string) $store->webhookSecret();
            } catch (UnreadableSecret $e) {
                report($e); // fails closed for this store only
                $secret = '';
            }
            $given = (string) $request->header('X-WC-Webhook-Signature', '');
            if ($secret === '' || $given === '' || ! hash_equals(base64_encode(hash_hmac('sha256', $body, $secret, true)), $given)) {
                RateLimiter::hit($this->failureKey($request), 60);

                throw Problem::make(401, 'invalid-signature', 'Invalid signature.');
            }

            $topic = (string) $request->header('X-WC-Webhook-Topic', '');
            if (! in_array($topic, SetUpWooCommerceStore::TOPICS, true)) {
                return response()->json(['ok' => true, 'ignored' => true]);
            }
            $payload = json_decode($body, true);
            if (! is_array($payload)) {
                throw Problem::badRequest('invalid-body', 'The body is not a JSON object.');
            }
            // a replayed delivery (same topic, same body) is stored once; an older version is dropped when processed
            $accept->handle($route['store_id'], 'woocommerce/'.$topic, hash('sha256', $topic.'|'.$body), $payload);

            return response()->json(['ok' => true]);
        });
    }

    /** @return array{url: string, domain: string} */
    private function site(WooCommerceConnect $connect, string $url): array
    {
        try {
            return $connect->site($url);
        } catch (UnsafeUrl $e) {
            throw Problem::unprocessable('unsafe-url', $e->getMessage(), ['reason' => $e->reason]);
        }
    }

    private function refuseIfFlooding(Request $request): void
    {
        if (RateLimiter::tooManyAttempts($this->failureKey($request), self::FAILURES_PER_MINUTE)) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many invalid webhook deliveries.', [], [
                'Retry-After' => (string) RateLimiter::availableIn($this->failureKey($request)),
            ]);
        }
    }

    private function failureKey(Request $request): string
    {
        return 'webhook-failures:woocommerce:ip:'.$request->ip();
    }
}
