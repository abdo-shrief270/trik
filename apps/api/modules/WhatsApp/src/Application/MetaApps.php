<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Features\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Jobs\ReleaseMetaCallback;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\MetaApp;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\MetaAppGraph;

/**
 * The rows of sellers' own Meta apps, inside the workspace: saved with their first number, shared by the workspace's
 * numbers on the same app, gone with the last one. Never calls Meta (OwnMetaApp does).
 */
final class MetaApps
{
    /**
     * Inside ConnectNumber's transaction. A new secret also renews the proof its other numbers send with.
     */
    public function save(OwnAppDetails $details): MetaApp
    {
        $app = MetaApp::query()->where('app_id', $details->appId)->lockForUpdate()->first();
        if ($app === null) {
            return MetaApp::query()->create([
                'app_id' => $details->appId,
                'credentials' => ['app_secret' => $details->appSecret, 'verify_token' => self::newVerifyToken()],
            ]);
        }
        try {
            [$secret, $verify] = [$app->appSecret(), $app->verifyToken()];
        } catch (UnreadableSecret) {
            [$secret, $verify] = ['', '']; // written again below: the way out of an unreadable value
        }
        if ($secret !== $details->appSecret || $verify === '') {
            $app->forceFill(['credentials' => ['app_secret' => $details->appSecret, 'verify_token' => $verify !== '' ? $verify : self::newVerifyToken()]])->save();
            foreach (WhatsAppNumber::query()->where('meta_app_id', $app->id)->lockForUpdate()->get() as $number) {
                try {
                    $token = $number->accessToken();
                } catch (UnreadableSecret) {
                    continue; // its own form replaces the token
                }
                if ($token !== '') {
                    $number->forceFill(['credentials' => [...$number->credentials, 'appsecret_proof' => MetaAppGraph::proof($token, $details->appSecret)]])->save();
                }
            }
        }

        return $app;
    }

    /**
     * A number left an app (disconnected, moved, or given another app). $before is the number as it was. The app's row goes
     * with its last number, its secrets with it; Meta is asked, on the queue, to stop calling the address. Call it inside the
     * change's transaction, after the number was saved.
     */
    public function left(string $metaAppId, ?string $wabaId, ?string $accessToken): void
    {
        $app = MetaApp::query()->whereKey($metaAppId)->lockForUpdate()->first();
        if ($app === null) {
            return;
        }
        $still = WhatsAppNumber::query()->where('meta_app_id', $app->id)->where('status', 'active');
        try {
            $secret = $app->appSecret();
        } catch (UnreadableSecret) {
            $secret = '';
        }
        if ($wabaId !== null && $accessToken !== null && $accessToken !== '' && $secret !== '' && ! (clone $still)->where('waba_id', $wabaId)->exists()) {
            ReleaseMetaCallback::dispatch($wabaId, $accessToken, $secret, WebhookUrls::forMetaApp($app->id))->afterCommit();
        }
        if (! $still->exists()) {
            $app->delete();
        }
    }

    public function newVerifyTokenFor(MetaApp $app): string
    {
        return DB::transaction(function () use ($app): string {
            $locked = MetaApp::query()->whereKey($app->id)->lockForUpdate()->firstOrFail();
            $token = self::newVerifyToken();
            $locked->forceFill(['credentials' => ['app_secret' => $locked->appSecret(), 'verify_token' => $token], 'callback_confirmed_at' => null])->save();
            $app->setRawAttributes($locked->getAttributes(), true);

            return $token;
        });
    }

    /**
     * The active number on a seller's own app with this phone: when the same phone is connected again through Trik's signup
     * or 360dialog, it stays the same number here, with its conversations and settings. $phone comes from the provider, never
     * from a form.
     */
    public function numberWithPhone(?string $phone): ?string
    {
        $digits = self::digits($phone);
        if (strlen($digits) < 8) {
            return null;
        }
        foreach (WhatsAppNumber::query()->whereNotNull('meta_app_id')->where('status', 'active')->get(['id', 'display_phone_number']) as $number) {
            if (self::digits($number->display_phone_number) === $digits) {
                return $number->id;
            }
        }

        return null;
    }

    /**
     * What the API says about each number's app, never a secret:
     *  - `own_app`: the seller's app, or null;
     *  - `needs_own_app`: connected by hand on Meta's Cloud API before the app's details were asked for, and nothing ever
     *    arrived: it sends, and can't receive until they are added (feature `own_meta_app`).
     *
     * @param  iterable<WhatsAppNumber>  $numbers
     * @return array<string, array{own_app: array<string, mixed>|null, needs_own_app: bool, webhook_url: string}>
     */
    public function describe(iterable $numbers): array
    {
        $numbers = collect($numbers)->values();
        $ids = $numbers->pluck('meta_app_id')->filter()->unique()->values();
        $apps = $ids->isEmpty() ? collect() : MetaApp::query()->whereKey($ids->all())->get()->keyBy('id');
        $silent = $numbers->filter(fn (WhatsAppNumber $n): bool => $n->provider === Provider::MetaCloud && $n->status === 'active' && ! $n->is_test
            && $n->meta_app_id === null && $n->webhook_verified_at === null);
        // a number that came through Trik's own signup is on Trik's app: it is only waiting for its first message
        $signedUp = $silent->isEmpty() ? [] : DB::table('whatsapp_onboardings')->whereIn('number_id', $silent->pluck('id')->all())->pluck('number_id')->all();
        $described = [];
        foreach ($numbers as $n) {
            $app = $n->meta_app_id === null ? null : $apps->get($n->meta_app_id);
            $described[$n->id] = [
                'own_app' => $app instanceof MetaApp ? self::present($app, $n) : null,
                'needs_own_app' => $silent->contains('id', $n->id) && ! in_array($n->id, $signedUp, true) && Features::enabled('own_meta_app', $n->workspace_id),
                'webhook_url' => $app instanceof MetaApp ? WebhookUrls::forMetaApp($app->id) : WebhookUrls::forNumber($n->id, $n->provider),
            ];
        }

        return $described;
    }

    /** @return array<string, mixed> */
    private static function present(MetaApp $app, WhatsAppNumber $number): array
    {
        return [
            'app_id' => $app->app_id,
            'callback_url' => WebhookUrls::forMetaApp($app->id),
            'state' => $number->own_app_verified_at !== null ? 'receiving' : 'waiting',
            'callback' => $app->callback_mode,
            'callback_error' => $app->callback_error,
            'callback_confirmed_at' => $app->callback_confirmed_at?->toIso8601String(),
            'verified_at' => $number->own_app_verified_at?->toIso8601String(),
            'token_expires_at' => $number->own_app_token_expires_at?->toIso8601String(),
        ];
    }

    private static function newVerifyToken(): string
    {
        return Str::random(40);
    }

    private static function digits(?string $phone): string
    {
        return (string) preg_replace('/\D+/', '', (string) $phone);
    }
}
