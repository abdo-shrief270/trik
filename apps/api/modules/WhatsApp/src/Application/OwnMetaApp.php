<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\MetaApp;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\MetaAppGraph;
use Modules\WhatsApp\Infrastructure\WebhookRouter;
use Modules\Workspaces\Application\AuditLog;
use SensitiveParameter;

/**
 * A number on the seller's own Meta app (docs/integrations/own-meta-app.md), in the active workspace: checked with Meta
 * (OwnAppChecks), saved (ConnectNumber, encrypted), then its callback address set at Meta where Meta allows it with the
 * seller's own token and secret. The address and the verify token are saved first: Meta may call them while it answers.
 *
 * The verify token leaves Trik only in the answers of this class, until Meta confirmed the address; after that only a new
 * one can be made (`renewCallback`). The app secret and the access token never leave it.
 *
 * Audited: `whatsapp.number_connected` (via own_app), `whatsapp.own_app_updated`, `whatsapp.own_app_callback_renewed`.
 */
final class OwnMetaApp
{
    public const string FEATURE = 'own_meta_app';

    /** Every check asks Meta about a secret someone typed: enough for a person, too few for guessing. */
    public const int CHECKS_PER_HOUR = 30;

    /** What the app must be sent; `messages` is the one that matters (replies, taps, delivery receipts). */
    private const array FIELDS = ['messages', 'message_template_status_update', 'account_update', 'phone_number_quality_update', 'phone_number_name_update'];

    private const float CALLBACK_BUDGET_SECONDS = 10.0;

    public function __construct(
        private readonly OwnAppChecks $checks,
        private readonly ConnectNumber $connect,
        private readonly MetaApps $apps,
        private readonly MetaAppGraph $graph,
        private readonly ProviderRegistry $providers,
        private readonly WebhookRouter $router,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    /**
     * A number that isn't connected yet.
     *
     * @param  array{app_id: string, app_secret: string, access_token: string, waba_id: string, external_id: string, pin?: string|null}  $in
     * @return array{number: WhatsAppNumber, verify_token: string|null}
     */
    public function connect(#[SensitiveParameter] array $in, string $userId): array
    {
        $this->room();
        $number = $this->checkAndSave($in, null);
        $this->audit->workspace($number->workspace_id, 'whatsapp.number_connected', $userId, null, [
            'number_id' => $number->id, 'provider' => $number->provider->value, 'display_phone_number' => $number->display_phone_number, 'via' => 'own_app', 'app_id' => $in['app_id'],
        ]);

        return $this->withCallback($number);
    }

    /**
     * Adds the app to a connected number, replaces its token or its secret, or moves the number to the app from Trik's own
     * app or 360dialog. What isn't given stays as it is.
     *
     * @param  array{app_id?: string|null, app_secret?: string|null, access_token?: string|null, waba_id?: string|null, external_id?: string|null, pin?: string|null}  $in
     * @return array{number: WhatsAppNumber, verify_token: string|null}
     */
    public function change(WhatsAppNumber $number, #[SensitiveParameter] array $in, string $userId): array
    {
        if ($number->status !== 'active') {
            throw Problem::conflict('number-disconnected', 'This number is disconnected. Connect it again.');
        }
        if ($number->is_test || ! in_array($number->provider, [Provider::MetaCloud, Provider::Dialog360], true)) {
            throw Problem::unprocessable('own-app-unsupported', 'This number can not use a Meta app.');
        }
        $this->room();

        $given = array_filter($in, fn (mixed $v): bool => is_string($v) && $v !== '');
        $onMeta = $number->provider === Provider::MetaCloud;
        $current = $number->meta_app_id === null ? null : MetaApp::query()->find($number->meta_app_id);
        try {
            [$token, $secret] = [$onMeta ? $number->accessToken() : '', $current?->appSecret() ?? ''];
        } catch (UnreadableSecret) {
            [$token, $secret] = ['', '']; // both are asked for again
        }
        $appId = $given['app_id'] ?? $current->app_id ?? '';
        $details = [
            'app_id' => $appId,
            'app_secret' => $given['app_secret'] ?? ($appId === $current?->app_id ? $secret : ''), // another app has another secret
            'access_token' => $given['access_token'] ?? $token,
            'waba_id' => $given['waba_id'] ?? ($onMeta ? (string) $number->waba_id : ''),
            'external_id' => $onMeta ? $number->external_id : ($given['external_id'] ?? ''),
            'pin' => $given['pin'] ?? null,
        ];
        $errors = [];
        foreach (['app_id', 'app_secret', 'access_token', 'waba_id', 'external_id'] as $field) {
            if ($details[$field] === '') {
                $errors[$field] = ['This is needed.'];
            }
        }
        if ($errors !== []) {
            throw Problem::invalid($errors);
        }

        $before = ['provider' => $number->provider->value, 'app_id' => $current?->app_id];
        $saved = $this->checkAndSave($details, $number);
        $this->audit->workspace($saved->workspace_id, 'whatsapp.own_app_updated', $userId, null, [
            'number_id' => $saved->id, 'before' => $before, 'after' => ['provider' => $saved->provider->value, 'app_id' => $details['app_id']],
            'replaced' => array_values(array_intersect(['app_id', 'app_secret', 'access_token', 'waba_id'], array_keys($given))), // the names only
        ]);

        return $this->withCallback($saved);
    }

    /**
     * A new verify token, and the address set at Meta again.
     *
     * @return array{number: WhatsAppNumber, verify_token: string|null}
     */
    public function renewCallback(WhatsAppNumber $number, string $userId): array
    {
        $app = $number->status === 'active' && $number->meta_app_id !== null ? MetaApp::query()->find($number->meta_app_id) : null;
        if ($app === null) {
            throw Problem::conflict('own-app-missing', 'This number does not use its own Meta app.');
        }
        $this->room();
        $this->apps->newVerifyTokenFor($app);
        $this->audit->workspace($number->workspace_id, 'whatsapp.own_app_callback_renewed', $userId, null, ['number_id' => $number->id, 'app_id' => $app->app_id]);

        return $this->withCallback($number);
    }

    /** @param array{app_id: string, app_secret: string, access_token: string, waba_id: string, external_id: string, pin?: string|null} $in */
    private function checkAndSave(#[SensitiveParameter] array $in, ?WhatsAppNumber $moving): WhatsAppNumber
    {
        // refused before Meta is asked anything: the System Lab and suspended accounts, and a number of somebody else's
        try {
            $this->providers->for(new ConnectedNumber('', Provider::MetaCloud, $in['external_id'], $in['waba_id'], []));
        } catch (InvalidArgumentException|ProviderRequestFailed) {
            throw Problem::forbidden('own-app-unsupported', 'This workspace can not connect a real number.');
        }
        $route = $this->router->byExternalId(Provider::MetaCloud, $in['external_id']);
        if ($route !== null && $route['workspace_id'] !== $this->tenant->require()) {
            throw Problem::conflict('number-connected-elsewhere', 'This number is connected to another Trik workspace. Disconnect it there first.');
        }
        $same = WhatsAppNumber::query()->where('provider', Provider::MetaCloud)->where('external_id', $in['external_id'])->first();
        if ($same !== null && $same->id !== $moving?->id && ($moving !== null || $same->status === 'active')) {
            throw Problem::conflict('number-already-connected', 'This number is already in this workspace.');
        }

        $checked = $this->checks->run($in['app_id'], $in['app_secret'], $in['access_token'], $in['waba_id'], $in['external_id'], $in['pin'] ?? null);
        // Said only now: Meta has agreed that this app and this account are theirs. A workspace already on both keeps working.
        $here = $this->router->workspacesOnApp($in['app_id'], $in['waba_id']);
        if ($here !== [] && ! in_array($this->tenant->require(), $here, true)) {
            throw Problem::conflict('own-app-account-elsewhere', 'Another Trik workspace receives this WhatsApp Business Account\'s messages through this app. Meta sends them to one address only: connect the number there, or use another Meta app here.');
        }
        if ($moving !== null && $moving->provider !== Provider::MetaCloud && ! self::samePhone($moving->display_phone_number, $checked['display_phone_number'])) {
            throw Problem::unprocessable('own-app-number-other-phone', 'This phone number id belongs to another phone. Connect it as a new number.');
        }

        try {
            return $this->connect->handle(
                Provider::MetaCloud,
                $in['external_id'],
                ['access_token' => $in['access_token'], 'appsecret_proof' => MetaAppGraph::proof($in['access_token'], $in['app_secret'])],
                $in['waba_id'],
                $checked['display_phone_number'],
                ownApp: new OwnAppDetails($in['app_id'], $in['app_secret'], $checked['token_expires_at']),
                replaces: $moving?->id,
            );
        } catch (ProviderRequestFailed $e) {
            throw $e->retryable ? OwnAppChecks::unavailable()
                : Problem::unprocessable('own-app-number-refused', 'Meta did not give the number\'s details with this access token.');
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'whatsapp_meta_apps')) {
                // one connection of a number at a time (ConnectNumber's lock), so it is another workspace's, disconnected or not
                throw Problem::conflict('number-connected-elsewhere', 'This number is connected to another Trik workspace. Disconnect it there first.');
            }
            // the same app saved by another request a moment ago: trying again works
            throw Problem::conflict(ConnectNumber::IN_PROGRESS, 'This number is being connected by another request. Try again in a moment.');
        }
    }

    /** @return array{number: WhatsAppNumber, verify_token: string|null} */
    private function withCallback(WhatsAppNumber $number): array
    {
        $app = MetaApp::query()->findOrFail($number->meta_app_id);
        $error = $this->setAtMeta($app, $number);
        $app->refresh(); // Meta's handshake may have been answered meanwhile
        $app->forceFill(['callback_mode' => $error === null ? 'automatic' : 'manual', 'callback_error' => $error])->save();

        return ['number' => $number->refresh(), 'verify_token' => $app->callback_confirmed_at === null ? $app->verifyToken() : null];
    }

    /**
     * Two things at Meta: the app is sent the `messages` field (its own callback address), and the business account sends
     * its messages to this app at this address. An address of somebody else's on the app is never replaced, another Trik
     * workspace's neither: the account's own address (the override) is enough for messages then. Returns what is left for the seller: `app` (in the app's
     * dashboard) or `account` (the account did not accept it), or null.
     */
    private function setAtMeta(MetaApp $app, WhatsAppNumber $number): ?string
    {
        [$secret, $verify, $url] = [$app->appSecret(), $app->verifyToken(), WebhookUrls::forMetaApp($app->id)];
        $deadline = microtime(true) + self::CALLBACK_BUDGET_SECONDS;
        $appToken = MetaAppGraph::appToken($app->app_id, $secret);
        $error = null;

        try {
            $path = '/'.$app->app_id.'/subscriptions';
            $current = collect((array) ($this->graph->call('get', $path, $appToken, $secret, $deadline)['data'] ?? []))
                ->first(fn (mixed $s): bool => is_array($s) && ($s['object'] ?? null) === 'whatsapp_business_account');
            $set = is_array($current) && is_string($current['callback_url'] ?? null) ? $current['callback_url'] : '';
            $theirs = WebhookUrls::metaAppIn($set);
            $theirs = $theirs === null || $theirs === $app->id ? null : $this->router->byMetaApp($theirs);
            if ($set === '' || (str_starts_with($set, WebhookUrls::base().'/webhooks/whatsapp/') && ($theirs === null || $theirs === $app->workspace_id))) {
                $this->graph->call('post', $path, $appToken, $secret, $deadline, [
                    'object' => 'whatsapp_business_account', 'callback_url' => $url, 'verify_token' => $verify, 'fields' => implode(',', self::FIELDS),
                ]);
            } elseif (! collect((array) ($current['fields'] ?? []))->contains(fn (mixed $f): bool => (is_array($f) ? ($f['name'] ?? null) : $f) === 'messages')) {
                $error = 'app';
            }
        } catch (ProviderRequestFailed) {
            $error = 'app'; // Meta's pages disagree on whether WhatsApp can be set this way: the dashboard always can
        }

        try {
            $path = '/'.$number->waba_id.'/subscribed_apps';
            $token = $number->accessToken();
            $this->graph->call('post', $path, $token, $secret, $deadline);
            $this->graph->call('post', $path, $token, $secret, $deadline, ['override_callback_uri' => $url, 'verify_token' => $verify]);
        } catch (ProviderRequestFailed) {
            $error ??= 'account';
        }

        return $error;
    }

    private function room(): void
    {
        $key = 'own-app-checks:'.$this->tenant->require();
        if (RateLimiter::tooManyAttempts($key, self::CHECKS_PER_HOUR)) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many tries. Wait a little, then try again.', [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 3600);
    }

    /** Unknown here (a 360dialog number connected by hand without its phone): the seller's word is all there is. */
    private static function samePhone(?string $ours, ?string $metas): bool
    {
        $digits = function (?string $phone): string {
            try {
                return PhoneNumber::fromString((string) $phone)->digits;
            } catch (InvalidArgumentException) {
                return '';
            }
        };

        return $digits($ours) === '' || $digits($ours) === $digits($metas);
    }
}
