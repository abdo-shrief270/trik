<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Cache\Durable;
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
 */
final class ConnectNumber
{
    public function __construct(private readonly ProviderRegistry $providers, private readonly NumberLimits $limits, private readonly WebhookRouter $router) {}

    /** Longer than the provider's calls (number info and webhook) can take. */
    private const int LOCK_SECONDS = 120;

    public const string IN_PROGRESS = 'number-connect-in-progress';

    /** @param array<string, string> $credentials */
    public function handle(Provider $provider, string $externalId, array $credentials, ?string $wabaId = null, ?string $displayPhoneNumber = null, bool $test = false): WhatsAppNumber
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
            return $this->connect($provider, $externalId, $credentials, $wabaId, $displayPhoneNumber, $test);
        } finally {
            $lock->release();
        }
    }

    private static function inProgress(): Problem
    {
        return Problem::conflict(self::IN_PROGRESS, 'This number is being connected by another request. Try again in a moment.');
    }

    /** @param array<string, string> $credentials */
    private function connect(Provider $provider, string $externalId, array $credentials, ?string $wabaId, ?string $displayPhoneNumber, bool $test): WhatsAppNumber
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

        return DB::transaction(function () use ($provider, $externalId, $credentials, $wabaId, $displayPhoneNumber, $test, $counts, $id, $info, $workspaceId): WhatsAppNumber {
            $number = WhatsAppNumber::query()->where('provider', $provider)->where('external_id', $externalId)->lockForUpdate()->first();
            if ($number !== null && $number->id !== $id) {
                // connected at the same moment by another request: its webhook URL is the one that counts
                throw self::inProgress();
            }
            if ($counts && $number?->status !== 'active') {
                $this->limits->reserve($workspaceId);
            }
            $number ??= (new WhatsAppNumber)->forceFill(['id' => $id, 'provider' => $provider, 'external_id' => $externalId]);
            $number->forceFill([
                'waba_id' => $wabaId,
                'display_phone_number' => $displayPhoneNumber,
                'credentials' => $credentials,
                'status' => 'active',
                'disconnected_at' => null,
                'is_test' => $test,
            ])->save();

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
}
