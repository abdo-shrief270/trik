<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\Controllers;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Modules\WhatsApp\Application\AcceptWebhook;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\MetaApp;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\WebhookRouter;
use Throwable;

/**
 * Webhook intake. Stores the raw delivery and answers at once; processing happens on the queue.
 *  - per-number providers (360dialog, fake): POST /webhooks/whatsapp/{provider}/{number}
 *  - Meta Cloud API, Trik's own app:         GET|POST /webhooks/whatsapp/meta_cloud (one address for every number)
 *  - Meta Cloud API, a seller's own app:     GET|POST /webhooks/whatsapp/meta_app/{app}
 */
final class WebhookController
{
    /** Wrong secret on a known number, or an unsigned Meta call. */
    public const FAILURES_PER_MINUTE = 60;

    /**
     * Unknown number ids per IP. Higher, because a provider may keep calling a number that was
     * removed, and all of a provider's traffic comes from a few IPs shared by every seller.
     */
    public const UNKNOWN_PER_MINUTE = 300;

    public function __construct(
        private readonly WebhookRouter $router,
        private readonly ProviderRegistry $providers,
        private readonly TenantContext $context,
        private readonly AcceptWebhook $accept,
    ) {}

    public function perNumber(Request $request, string $provider, string $number): JsonResponse
    {
        $this->refuseIfFlooding($request, null, self::UNKNOWN_PER_MINUTE);
        $route = $this->router->byNumberId($number);

        if ($route === null || $route['provider']->value !== $provider || $route['provider'] === Provider::MetaCloud) {
            $this->failed($request);

            throw Problem::notFound('unknown-number', 'Unknown number.');
        }

        $this->refuseIfFlooding($request, 'number:'.$number);

        return $this->context->run($route['workspace_id'], function () use ($request, $route, $number): JsonResponse {
            $record = WhatsAppNumber::query()->findOrFail($number);
            $adapter = $this->providers->webhooks($route['provider']);

            try {
                $secret = $record->webhookSecret();
            } catch (UnreadableSecret $e) {
                report($e); // fails closed for this number only: a 401, never a 500 the provider retries forever
                $secret = null;
            }

            if (! $adapter->verify($this->headers($request), $request->getContent(), $secret)) {
                // a known number with a wrong secret counts against that number only, never the
                // provider's shared IP (one misconfigured number must not block everyone's webhooks)
                $this->failed($request, 'number:'.$record->id);

                throw Problem::make(401, 'invalid-signature', 'Invalid signature.');
            }

            $this->accept->handle($record->id, $route['provider'], $this->payload($request));

            return response()->json(['ok' => true]);
        });
    }

    /** Meta's subscription handshake. */
    public function metaVerify(Request $request): Response
    {
        $token = (string) config('whatsapp.providers.meta_cloud.webhook_verify_token', '');

        if ($request->query('hub_mode') === 'subscribe' && $token !== '' && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403);
    }

    public function meta(Request $request): JsonResponse
    {
        $this->refuseIfFlooding($request);
        $adapter = $this->providers->webhooks(Provider::MetaCloud);

        if (! $adapter->verify($this->headers($request), $request->getContent(), null)) {
            $this->failed($request);

            throw Problem::make(401, 'invalid-signature', 'Invalid signature.');
        }

        $payload = $this->payload($request);

        // One delivery can carry several numbers: store one event per number, in its own workspace.
        foreach ($this->splitByNumber($payload) as $phoneNumberId => $part) {
            // account-level changes (template statuses, quality, account updates: #52, #54) name the WABA: one event per
            // workspace that has a number on it, stored on that workspace's first such number
            $routes = str_starts_with((string) $phoneNumberId, 'waba:')
                ? $this->router->byWaba(substr((string) $phoneNumberId, 5))
                : array_filter([$this->router->onTrikApp((string) $phoneNumberId)]);

            foreach ($routes as $route) {
                $this->context->run($route['workspace_id'], fn () => $this->accept->handle($route['number_id'], Provider::MetaCloud, $part));
            }
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Meta's handshake at a seller's own address: only that app's verify token is answered, and an unknown address looks the
     * same as a wrong token.
     */
    public function ownAppVerify(Request $request, string $app): Response
    {
        $this->refuseOwnAppFlood($request, $app);
        $workspace = $this->router->byMetaApp($app);
        if ($workspace === null) {
            $this->ownAppFailed($request, $app, known: false);

            return response('Forbidden', 403);
        }

        return $this->context->run($workspace, function () use ($request, $app): Response {
            $record = MetaApp::query()->findOrFail($app);
            $token = $this->secret(fn (): string => $record->verifyToken());
            $sent = $request->query('hub_verify_token');
            $challenge = $request->query('hub_challenge');

            if ($request->query('hub_mode') !== 'subscribe' || $token === '' || ! is_string($sent) || ! hash_equals($token, $sent)
                || ! is_string($challenge) || preg_match('/^[A-Za-z0-9_-]{1,255}\z/', $challenge) !== 1) {
                $this->ownAppFailed($request, $app);

                return response('Forbidden', 403);
            }
            $record->forceFill(['callback_confirmed_at' => now()])->save();

            return response($challenge, 200, ['Content-Type' => 'text/plain', 'X-Content-Type-Options' => 'nosniff']);
        });
    }

    /**
     * A delivery from a seller's own app: signed with that app's secret, and only for the numbers this workspace has on that
     * app. Whatever else the payload names (another seller's number, another workspace's account, a number of this seller's
     * that isn't in Trik) is dropped: the signature proves who sent it, not whose number it is. The answer is 200 either way:
     * Meta sends a business account's every number, and repeats for days what it thinks was refused. An unknown address
     * answers what a wrong signature does.
     */
    public function ownApp(Request $request, string $app): JsonResponse
    {
        $this->refuseOwnAppFlood($request, $app);
        $workspace = $this->router->byMetaApp($app);
        if ($workspace === null) {
            $this->ownAppFailed($request, $app, known: false);

            throw Problem::make(401, 'invalid-signature', 'Invalid signature.');
        }

        return $this->context->run($workspace, function () use ($request, $app): JsonResponse {
            $record = MetaApp::query()->findOrFail($app);
            $secret = $this->secret(fn (): string => $record->appSecret()); // '' never verifies

            if (! $this->providers->webhooks(Provider::MetaCloud)->verify($this->headers($request), $request->getContent(), $secret)) {
                $this->ownAppFailed($request, $app);

                throw Problem::make(401, 'invalid-signature', 'Invalid signature.');
            }

            $numbers = WhatsAppNumber::query()->where('meta_app_id', $record->id)->where('provider', Provider::MetaCloud)->where('status', 'active')
                ->orderBy('created_at')->orderBy('id')->get(['id', 'workspace_id', 'external_id', 'waba_id', 'meta_app_id', 'own_app_verified_at']);
            foreach ($this->splitByNumber($this->payload($request)) as $names => $part) {
                $names = (string) $names;
                $number = str_starts_with($names, 'waba:') ? $numbers->firstWhere('waba_id', substr($names, 5)) : $numbers->firstWhere('external_id', $names);
                if ($number === null) {
                    continue;
                }
                $this->accept->handle($number->id, Provider::MetaCloud, $part);
                if ($number->own_app_verified_at === null && ! str_starts_with($names, 'waba:')) { // the account's news isn't a customer's message
                    $this->firstDelivery($number);
                }
            }

            return response()->json(['ok' => true]);
        });
    }

    /** "Waiting for the first message" turns green, on every open screen. */
    private function firstDelivery(WhatsAppNumber $number): void
    {
        // only while it is still on this app: it may have moved since it was read
        $first = WhatsAppNumber::query()->whereKey($number->id)->where('meta_app_id', $number->meta_app_id)->whereNull('own_app_verified_at')->update(['own_app_verified_at' => now()]);
        if ($first === 0) {
            return;
        }
        try {
            app(Realtime::class)->publish([['channel' => 'inbox:'.$number->workspace_id, 'data' => ['type' => 'whatsapp.number_receiving', 'number_id' => $number->id]]]);
        } catch (Throwable $e) {
            report($e); // the page asks again by itself
        }
    }

    /** @param callable(): string $read */
    private function secret(callable $read): string
    {
        try {
            return $read();
        } catch (UnreadableSecret $e) {
            report($e); // fails closed for this app only, never a 500 Meta repeats for days

            return '';
        }
    }

    /**
     * Only invalid deliveries are counted, never valid ones (providers send thousands per second):
     * more than FAILURES_PER_MINUTE from one IP (unknown numbers, unsigned Meta calls), or for one
     * number (wrong secret), and that IP or number is refused for a minute.
     */
    private function refuseIfFlooding(Request $request, ?string $scope = null, int $limit = self::FAILURES_PER_MINUTE): void
    {
        $key = $this->failureKey($request, $scope);

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many invalid webhook deliveries.', [], [
                'Retry-After' => (string) RateLimiter::availableIn($key),
            ]);
        }
    }

    private function failed(Request $request, ?string $scope = null): void
    {
        RateLimiter::hit($this->failureKey($request, $scope), 60);
    }

    /**
     * A seller's own address. All of Meta's calls, for every seller, come from the same few IPs, so bad calls count for one
     * address and one IP together: a stranger holds up only themselves, and an app that Meta keeps calling for days after
     * it was disconnected holds up nobody. Going through many unknown addresses counts per IP, each address once a minute,
     * and never against Trik's own shared address.
     */
    private function refuseOwnAppFlood(Request $request, string $app): void
    {
        $this->refuseIfFlooding($request, 'meta-apps-unknown:'.$request->ip(), self::UNKNOWN_PER_MINUTE);
        $this->refuseIfFlooding($request, self::ownAppScope($request, $app));
    }

    private function ownAppFailed(Request $request, string $app, bool $known = true): void
    {
        $this->failed($request, self::ownAppScope($request, $app));
        if (! $known && RateLimiter::attempts($this->failureKey($request, self::ownAppScope($request, $app))) === 1) {
            $this->failed($request, 'meta-apps-unknown:'.$request->ip());
        }
    }

    private static function ownAppScope(Request $request, string $app): string
    {
        return 'meta-app:'.strtolower($app).':'.$request->ip();
    }

    /** Unknown numbers and unsigned calls of Trik's app count per IP; a bad secret counts for its number. */
    private function failureKey(Request $request, ?string $scope): string
    {
        return 'webhook-failures:'.($scope ?? 'ip:'.$request->ip());
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, array<string, mixed>>
     */
    private function splitByNumber(array $payload): array
    {
        $parts = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) (is_array($entry) ? ($entry['changes'] ?? []) : []) as $change) {
                $id = is_array($change) ? data_get($change, 'value.metadata.phone_number_id') : null;
                $waba = is_array($entry) && is_scalar($entry['id'] ?? null) ? (string) $entry['id'] : '';
                if ((! is_string($id) || $id === '') && is_array($change) && ($change['field'] ?? 'messages') !== 'messages' && preg_match('/^\d{1,25}$/', $waba) === 1) {
                    $id = 'waba:'.$waba;
                }

                if (is_string($id) && $id !== '') {
                    $parts[$id] ??= ['object' => $payload['object'] ?? 'whatsapp_business_account', 'entry' => []];
                    $parts[$id]['entry'][] = ['id' => is_array($entry) ? ($entry['id'] ?? null) : null, 'changes' => [$change]];
                }
            }
        }

        return $parts;
    }

    /** @return array<string, string> */
    private function headers(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = (string) ($values[0] ?? '');
        }

        return $headers;
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) ? $data : [];
    }
}
