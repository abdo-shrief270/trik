<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Cache\Durable;
use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\NumberInfo;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\WebhookRouter;
use RuntimeException;

/**
 * Connects a number in the active workspace with the provider credentials the seller got from onboarding (the in-app
 * signup, OnboardNumber, or by hand during the pilot). Registers the webhook where the provider allows it, and reads
 * the number's details and health where it can. A number that isn't active yet counts against the workspace's number
 * limit (NumberLimits; test and lab numbers don't).
 *
 * The provider is asked first, OUTSIDE any transaction (its calls take seconds and can time out): no row lock, no
 * workspace limit lock and no connection is held while WhatsApp answers. The number's id is chosen before (the existing
 * row's, or a new one) so the webhook URL can be set; then one short transaction locks the row, reserves the limit and
 * saves. A number connected in another workspace is refused before the provider is asked anything. A provider error
 * saves nothing.
 *
 * One connection of a number at a time (a lock on the durable store, 409 `number-connect-in-progress`): each one sets a
 * new webhook secret at the provider and then saves it, so two interleaved ones could leave the provider signing with
 * one secret and Trik checking the other, and every webhook of the number refused.
 *
 * A number on the seller's own Meta app comes with `$ownApp`, already checked with Meta (OwnMetaApp); connected any other
 * way, the number is on no such app, and leaves the one it was on. `$replaces`: the connected number that becomes this one
 * (the same phone on another provider or app), so its conversations and settings stay.
 */
final class ConnectNumber
{
    public function __construct(private readonly ProviderRegistry $providers, private readonly NumberLimits $limits, private readonly WebhookRouter $router, private readonly MetaApps $apps) {}

    /** Longer than the provider's calls (number info and webhook) can take. */
    private const int LOCK_SECONDS = 120;

    public const string IN_PROGRESS = 'number-connect-in-progress';

    /** @param array<string, string> $credentials */
    public function handle(Provider $provider, string $externalId, array $credentials, ?string $wabaId = null, ?string $displayPhoneNumber = null, bool $test = false, ?OwnAppDetails $ownApp = null, ?string $replaces = null): WhatsAppNumber
    {
        $locks = Durable::store()->getStore();
        if (! $locks instanceof LockProvider) {
            throw new RuntimeException('Connecting a number needs a cache store that supports locks (Redis in production).');
        }
        $lock = $locks->lock('whatsapp-connect:'.$provider->value.':'.hash('sha256', $externalId), self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw self::inProgress();
        }
        try {
            return $this->connect($provider, $externalId, $credentials, $wabaId, $displayPhoneNumber, $test, $ownApp, $replaces);
        } finally {
            $lock->release();
        }
    }

    private static function inProgress(): Problem
    {
        return Problem::conflict(self::IN_PROGRESS, 'This number is being connected by another request. Try again in a moment.');
    }

    /** @param array<string, string> $credentials */
    private function connect(Provider $provider, string $externalId, array $credentials, ?string $wabaId, ?string $displayPhoneNumber, bool $test, ?OwnAppDetails $ownApp, ?string $replaces): WhatsAppNumber
    {
        $workspaceId = app(TenantContext::class)->require();
        $counts = ! $test && $provider !== Provider::Lab;

        // connecting a number this workspace disconnected brings it back, with its history (DisconnectNumber)
        $existing = WhatsAppNumber::query()->where('provider', $provider)->where('external_id', $externalId)->first();
        if ($existing === null && $provider !== Provider::Lab) {
            $route = $this->router->byExternalId($provider, $externalId);
            if ($route !== null && $route['workspace_id'] !== $workspaceId) {
                throw Problem::conflict('number-connected-elsewhere', 'This number is connected to another Trik workspace. Disconnect it there first.');
            }
        }
        $existing ??= $replaces !== null ? WhatsAppNumber::query()->whereKey($replaces)->where('status', 'active')->first() : null;
        if ($counts && $existing?->status !== 'active') {
            $this->limits->check($workspaceId); // fail fast; reserved again under the lock below
        }

        $id = $existing->id ?? (new WhatsAppNumber)->newUniqueId();
        $credentials = [...$credentials, 'webhook_secret' => Str::random(48)];

        // the provider: before the transaction
        $adapter = $this->providers->for(new ConnectedNumber($id, $provider, $externalId, $wabaId, $credentials, $test));
        $info = $adapter->supports(Capability::NumberInfo) ? $adapter->numberInfo() : null;
        if ($adapter->supports(Capability::ConfigureWebhook)) {
            $adapter->configureWebhook(WebhookUrls::forNumber($id, $provider), $credentials['webhook_secret']);
        }

        return DB::transaction(function () use ($provider, $externalId, $credentials, $wabaId, $displayPhoneNumber, $test, $counts, $id, $info, $workspaceId, $ownApp, $replaces): WhatsAppNumber {
            $number = WhatsAppNumber::query()->where('provider', $provider)->where('external_id', $externalId)->lockForUpdate()->first()
                ?? ($replaces === $id ? WhatsAppNumber::query()->whereKey($id)->lockForUpdate()->first() : null);
            if ($number !== null && $number->id !== $id) {
                // connected at the same moment by another request: its webhook URL is the one that counts
                throw self::inProgress();
            }
            if ($counts && $number?->status !== 'active') {
                $this->limits->reserve($workspaceId);
            }
            $number ??= (new WhatsAppNumber)->forceFill(['id' => $id, 'provider' => $provider, 'external_id' => $externalId]);
            $app = $ownApp === null ? null : $this->apps->save($ownApp);
            $before = $number->exists ? clone $number : null;
            // another address or another app: "messages arrive" has to be seen again
            $moved = $before !== null && ($before->provider !== $provider || $before->external_id !== $externalId || $before->meta_app_id !== $app?->id);
            $leaves = $before?->meta_app_id !== null && ($before->meta_app_id !== $app?->id || $before->waba_id !== $wabaId) ? [$before->meta_app_id, $before->waba_id, self::accessToken($before)] : null;
            $number->forceFill([
                'provider' => $provider,
                'external_id' => $externalId,
                'meta_app_id' => $app?->id,
                'own_app_token_expires_at' => $ownApp?->tokenExpiresAt,
                ...($moved ? ['webhook_verified_at' => null, 'own_app_verified_at' => null] : []),
                'waba_id' => $wabaId,
                'display_phone_number' => $displayPhoneNumber,
                'credentials' => $credentials,
                'status' => 'active',
                'disconnected_at' => null,
                'is_test' => $test,
            ])->save();
            if ($leaves !== null) {
                $this->apps->left(...$leaves);
            }
            if ($moved) {
                DB::afterCommit(static fn () => app(NumberTemplates::class)->forget($number)); // the other account's templates
            }

            if ($info instanceof NumberInfo) {
                $number->forceFill([
                    'display_phone_number' => $info->displayPhoneNumber ?: $number->display_phone_number,
                    'verified_name' => $info->verifiedName,
                ])->save();
                NumberHealth::apply($number, $info);
            }

            return $number;
        });
    }

    private static function accessToken(WhatsAppNumber $number): ?string
    {
        try {
            return $number->accessToken();
        } catch (UnreadableSecret) {
            return null;
        }
    }
}
