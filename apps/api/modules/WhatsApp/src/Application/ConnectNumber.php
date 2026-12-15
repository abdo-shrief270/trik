<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * Connects a number in the active workspace with the provider credentials the seller got from onboarding (the in-app
 * signup, OnboardNumber, or by hand during the pilot). Registers the webhook where the provider allows it, and reads
 * the number's details and health where it can. A number that isn't active yet counts against the workspace's number
 * limit (NumberLimits; test and lab numbers don't).
 */
final class ConnectNumber
{
    public function __construct(private readonly ProviderRegistry $providers, private readonly NumberLimits $limits) {}

    /** @param array<string, string> $credentials */
    public function handle(Provider $provider, string $externalId, array $credentials, ?string $wabaId = null, ?string $displayPhoneNumber = null, bool $test = false): WhatsAppNumber
    {
        return DB::transaction(function () use ($provider, $externalId, $credentials, $wabaId, $displayPhoneNumber, $test): WhatsAppNumber {
            $attributes = [
                'waba_id' => $wabaId,
                'display_phone_number' => $displayPhoneNumber,
                'credentials' => [...$credentials, 'webhook_secret' => Str::random(48)],
                'status' => 'active',
                'is_test' => $test,
            ];
            // connecting a number this workspace disconnected brings it back, with its history (DisconnectNumber)
            $number = WhatsAppNumber::query()->where('provider', $provider)->where('external_id', $externalId)->lockForUpdate()->first();
            if (! $test && $provider !== Provider::Lab && $number?->status !== 'active') {
                $this->limits->reserve(app(TenantContext::class)->require());
            }
            if ($number !== null) {
                $number->forceFill($attributes)->save();
            } else {
                $number = WhatsAppNumber::query()->create(['provider' => $provider, 'external_id' => $externalId, ...$attributes]);
            }

            $adapter = $this->providers->for($number->toConnected());

            if ($adapter->supports(Capability::NumberInfo)) {
                $info = $adapter->numberInfo();
                $number->forceFill([
                    'display_phone_number' => $info->displayPhoneNumber ?: $number->display_phone_number,
                    'verified_name' => $info->verifiedName,
                ])->save();
                NumberHealth::apply($number, $info);
            }

            if ($adapter->supports(Capability::ConfigureWebhook)) {
                $adapter->configureWebhook(WebhookUrls::forNumber($number->id, $provider), (string) $number->webhookSecret());
            }

            return $number;
        });
    }
}
