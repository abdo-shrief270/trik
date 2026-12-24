<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Privacy\DataSubject;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Modules\Commerce\Application\AcceptStoreWebhook;
use Modules\Commerce\Application\Consent\BrowserBinding;
use Modules\Commerce\Application\Shopify\InstallFailed;
use Modules\Commerce\Application\Shopify\PendingInstall;
use Modules\Commerce\Application\Shopify\ShopifyApps;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Commerce\Application\Shopify\ShopifyWebhookHandler;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\Shopify\ShopifyApp;
use Modules\Commerce\Domain\Shopify\ShopifySignature;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Http\ConsentErrorPage;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\StoreRouter;
use Modules\Compliance\Application\RecordPrivacyRequest;
use Modules\Compliance\Domain\RequestKind;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Symfony\Component\HttpFoundation\Response;

/**
 * Everything Shopify calls (no session, no Trik auth; Shopify's HMAC is the authentication):
 *  - GET  /webhooks/shopify/app             the app URL (install link, Shopify admin): a connected shop goes to the web
 *                                           app; a new install starts OAuth at once, bound to this browser only
 *  - GET  /webhooks/shopify/oauth/callback  the end of the OAuth grant
 *  - POST /webhooks/shopify                 every webhook topic (X-Shopify-Topic)
 *  - POST /webhooks/shopify/compliance      the mandatory privacy webhooks
 */
final class ShopifyController
{
    /** Invalid deliveries from one IP per minute before that IP is refused for a minute. */
    public const FAILURES_PER_MINUTE = 60;

    public function app(Request $request, ShopifyInstall $install, StoreRouter $router): RedirectResponse
    {
        try {
            $shop = $install->verifyAppLaunch($request->query());
        } catch (InstallFailed $e) {
            return $this->toWeb(['shopify_error' => $e->reason]);
        }

        // A connected shop: the merchant opened Trik from their Shopify admin. byShop() only finds an ACTIVE store
        // (commerce_store_route); an uninstalled or disconnected one goes through OAuth again below. No token or
        // workspace is handed over here: the web app still needs the member's own session (notice for its banner).
        if ($router->byShop(Platform::Shopify, $shop->value) !== null) {
            return $this->toWeb(['shopify' => 'open', 'shop' => $shop->value, 'notice' => 'shopify-opened']);
        }

        // A new install (App Store, install link): Shopify wants OAuth at once. The grant is bound to this browser and to
        // no workspace; it waits for a signed-in member to claim it here (POST /v1/commerce/shopify/claim).
        try {
            [$hash, $cookie] = BrowserBinding::issue(BrowserBinding::SHOPIFY, ShopifyInstall::maxAge());
            $url = $install->startFromShopify($shop, $hash);
        } catch (Problem) {
            return $this->toWeb(['shopify_error' => 'shopify-not-configured']);
        }

        return redirect()->away($url)->withCookie($cookie);
    }

    public function callback(Request $request, ShopifyInstall $install): Response
    {
        try {
            $result = $install->finish($request->query(), BrowserBinding::nonce($request, BrowserBinding::SHOPIFY));
        } catch (InstallFailed $e) {
            if ($e->reason === 'browser-mismatch') {
                return ConsentErrorPage::response(BrowserBinding::SHOPIFY);
            }

            return $this->toWeb(['shopify_error' => $e->reason])->withCookie(BrowserBinding::forget(BrowserBinding::SHOPIFY));
        }

        if ($result instanceof PendingInstall) {
            // The web app signs the member in (in this browser) and lets them pick the workspace. It then claims the install
            // (POST /v1/commerce/shopify/claim {shop}) or, as today's screen does for ?connect=shopify, starts a bound
            // install, which Shopify approves at once (the scopes are granted): either way, only from this browser.
            return $this->toWeb(['connect' => 'shopify', 'shop' => $result->shop, 'claim' => '1'])
                ->withCookie(BrowserBinding::forget(BrowserBinding::SHOPIFY))->withCookie($result->cookie);
        }

        return $this->toWeb(['shopify' => 'connected', 'store' => $result->id])->withCookie(BrowserBinding::forget(BrowserBinding::SHOPIFY));
    }

    public function webhook(Request $request, StoreRouter $router, TenantContext $context, AcceptStoreWebhook $accept, SandboxWorkspaces $sandbox): JsonResponse
    {
        $this->refuseIfFlooding($request);
        $body = $request->getContent();
        $app = $this->verify($request, $body);
        $lab = $app === null;

        $topic = strtolower((string) $request->header('X-Shopify-Topic', ''));
        if (! in_array($topic, ShopifyWebhookHandler::TOPICS, true)) {
            return response()->json(['ok' => true, 'ignored' => 'topic']); // signed, but not one Trik uses
        }

        try {
            $shop = ShopDomain::fromShopify((string) $request->header('X-Shopify-Shop-Domain', ''));
        } catch (InvalidArgumentException) {
            throw Problem::badRequest('invalid-shop', 'Missing or invalid shop domain.');
        }

        if ($lab && ! $shop->isLab()) {
            $this->refuse($request);
        }

        $route = $router->byShop(Platform::Shopify, $shop->value);
        if ($route !== null && $lab && ! $sandbox->is($route['workspace_id'])) {
            $this->refuse($request);
        }
        if ($route === null) {
            // not connected (any more): answer 200 so Shopify doesn't keep retrying for 48 hours
            return response()->json(['ok' => true, 'ignored' => 'not-connected']);
        }

        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            throw Problem::badRequest('invalid-body', 'The body is not a JSON object.');
        }

        $delivery = (string) ($request->header('X-Shopify-Webhook-Id') ?: $request->header('X-Shopify-Event-Id') ?: hash('sha256', $topic.$body));

        $kept = $context->run($route['workspace_id'], function () use ($accept, $route, $topic, $delivery, $payload, $app): bool {
            // A shop may have two of Trik's apps for a while (the one connected from Trik, and the embedded one). Removing
            // the app the store no longer uses must not disconnect it; the orders both send are versioned (stale once).
            if ($topic === 'app/uninstalled' && $app !== null && ! $this->usesApp($route['store_id'], $app)) {
                return false;
            }
            $accept->handle($route['store_id'], $topic, $delivery, $payload);

            return true;
        });

        return response()->json($kept ? ['ok' => true] : ['ok' => true, 'ignored' => 'other-app']);
    }

    private function usesApp(string $storeId, ShopifyApp $app): bool
    {
        $used = Store::query()->whereKey($storeId)->first(['id', 'app_client_id'])?->app_client_id;

        return ($used ?? ShopifyApps::primary()?->clientId) === $app->clientId;
    }

    /**
     * Shopify's mandatory privacy webhooks (#333). Verified like any webhook; then every workspace that
     * ever held this shop gets its own privacy request (an uninstalled store still holds orders).
     * shop/redact is skipped where the store was reinstalled meanwhile (Shopify only sends it 48 hours
     * after an uninstall, but the seller may have come back since). Always 200 once verified.
     */
    public function compliance(Request $request, StoreRouter $router, TenantContext $context, RecordPrivacyRequest $record, SandboxWorkspaces $sandbox): JsonResponse
    {
        $this->refuseIfFlooding($request);
        $body = $request->getContent();
        $lab = $this->verify($request, $body) === null;

        $kind = match (strtolower((string) $request->header('X-Shopify-Topic', ''))) {
            'customers/data_request' => RequestKind::DataRequest,
            'customers/redact' => RequestKind::CustomerRedact,
            'shop/redact' => RequestKind::ShopRedact,
            default => null,
        };
        $payload = json_decode($body, true);
        if ($kind === null || ! is_array($payload)) {
            return response()->json(['ok' => true, 'ignored' => 'topic']);
        }

        try {
            $shop = ShopDomain::fromShopify((string) ($request->header('X-Shopify-Shop-Domain') ?: ($payload['shop_domain'] ?? '')));
        } catch (InvalidArgumentException) {
            throw Problem::badRequest('invalid-shop', 'Missing or invalid shop domain.');
        }
        if ($lab && ! $shop->isLab()) {
            $this->refuse($request);
        }

        $phone = data_get($payload, 'customer.phone');
        $phones = [];
        if (is_string($phone) && trim($phone) !== '') {
            try {
                $phones[] = PhoneNumber::fromString($phone)->digits;
            } catch (InvalidArgumentException) {
                // not a number we could hold anyway
            }
        }
        $orders = data_get($payload, $kind === RequestKind::DataRequest ? 'orders_requested' : 'orders_to_redact');
        $orderIds = is_array($orders) ? array_values(array_map('strval', array_filter($orders, fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id))))) : [];
        $delivery = (string) ($request->header('X-Shopify-Webhook-Id') ?: hash('sha256', $kind->value.$body));

        foreach ($router->history(Platform::Shopify, $shop->value) as $store) {
            if ($kind === RequestKind::ShopRedact && $store['status'] === StoreStatus::Active->value) {
                continue;
            }
            if ($lab && ! $sandbox->is($store['workspace_id'])) {
                continue; // the lab secret never reaches a real workspace
            }

            $subject = new DataSubject($phones, 'shopify', $orderIds, $store['store_id'], $kind === RequestKind::ShopRedact);
            $context->run($store['workspace_id'], fn () => $record->handle($kind, 'shopify', $shop->value, $delivery, $subject));
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Checks Shopify's signature: the app of Trik's whose secret signed it, or null when it was the System Lab's secret
     * (ADR 0014): the caller must then also require a lab shop of a sandbox workspace, so that secret can never sign
     * anything for a real store.
     */
    private function verify(Request $request, string $body): ?ShopifyApp
    {
        $signature = (string) $request->header('X-Shopify-Hmac-Sha256', '');
        $app = ShopifyApps::signerOfWebhook($body, $signature);
        if ($app !== null) {
            return $app;
        }
        if (ShopifySignature::verifyWebhook($body, $signature, ShopifyInstall::labSecrets())) {
            return null;
        }

        $this->refuse($request);
    }

    private function refuse(Request $request): never
    {
        RateLimiter::hit($this->failureKey($request), 60);

        throw Problem::make(401, 'invalid-signature', 'Invalid signature.');
    }

    /** @param array<string, string> $query */
    private function toWeb(array $query): RedirectResponse
    {
        return redirect()->away(rtrim((string) config('app.frontend_url'), '/').'/settings/stores?'.http_build_query($query));
    }

    /** Only invalid deliveries count; Shopify's valid traffic is never limited. */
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
        return 'webhook-failures:shopify:ip:'.$request->ip();
    }
}
