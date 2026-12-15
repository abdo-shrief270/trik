<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Contracts;

use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Onboarding\OnboardedNumber;
use Modules\WhatsApp\Domain\Onboarding\OnboardingFailed;
use Modules\WhatsApp\Domain\Onboarding\OnboardingLaunch;
use Modules\WhatsApp\Domain\Provider;

/**
 * Connecting a number through the provider's own signup (#48, #330): 360dialog's integrated onboarding, Meta's Embedded
 * Signup, or the Fake provider (instant, for development and tests). One adapter per provider, registered as
 * `whatsapp.adapters.<provider>.onboarding`. The seller's browser runs the provider's part; Trik starts it (state token,
 * launch data) and completes it with what the provider gave back.
 */
interface OnboardingProvider
{
    public function provider(): Provider;

    /** False until the owner set the provider's partner or app credentials (then 503 `onboarding-unavailable`). */
    public function configured(): bool;

    /** What the browser opens or runs. $returnUrl is Trik's page the provider sends the browser back to. */
    public function start(string $state, string $returnUrl): OnboardingLaunch;

    /**
     * Validation rules for the provider's fields in the completion request (what came back from the signup).
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array;

    /**
     * The number (its external id) the completion request claims, before anything is asked of the provider: Trik refuses
     * one that is connected in another workspace before a key is created or the number registered (either would cut
     * that workspace's connection off). Null when the request doesn't name it.
     *
     * @param  array<string, mixed>  $input  validated against rules()
     */
    public function claimedExternalId(array $input): ?string;

    /**
     * Turns what came back into a usable number: exchanges codes for tokens, checks the ids belong to that signup,
     * subscribes the app and registers the number where the provider needs it.
     *
     * @param  array<string, mixed>  $input  validated against rules()
     *
     * @throws OnboardingFailed the provider said no (cancelled, rejected, number elsewhere, invalid code)
     * @throws ProviderRequestFailed the provider failed or was unreachable (retryable says whether trying again helps)
     */
    public function complete(array $input): OnboardedNumber;
}
