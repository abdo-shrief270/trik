<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Onboarding;

use RuntimeException;

/** An onboarding adapter's final "no" (a retryable outage is a ProviderRequestFailed instead). */
final class OnboardingFailed extends RuntimeException
{
    public function __construct(public readonly OnboardingFailure $failure, ?string $providerMessage = null)
    {
        parent::__construct($providerMessage ?? $failure->detail());
    }
}
