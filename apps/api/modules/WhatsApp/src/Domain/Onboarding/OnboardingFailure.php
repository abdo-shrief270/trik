<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Onboarding;

/** Why an onboarding ended without a number: the stable problem code the API answers with, and its HTTP status. */
enum OnboardingFailure: string
{
    /** The seller closed the provider's window or said no. */
    case Cancelled = 'onboarding-cancelled';

    /** The provider refused the business or the number (review, policy, a forged or unknown id). */
    case Rejected = 'onboarding-rejected';

    /** The number is on WhatsApp (the app, or another provider's account): it must be removed there first. */
    case NumberRegisteredElsewhere = 'number-registered-elsewhere';

    /** The code or token from the signup is invalid or expired. */
    case TokenInvalid = 'onboarding-token-invalid';

    public function status(): int
    {
        return match ($this) {
            self::Cancelled, self::NumberRegisteredElsewhere => 409,
            self::Rejected, self::TokenInvalid => 422,
        };
    }

    public function detail(): string
    {
        return match ($this) {
            self::Cancelled => 'The WhatsApp signup was cancelled before it finished.',
            self::Rejected => 'WhatsApp did not accept this business or number.',
            self::NumberRegisteredElsewhere => 'This number is registered on WhatsApp elsewhere (the WhatsApp app or another provider). Remove it there, then try again.',
            self::TokenInvalid => 'The signup code is invalid or has expired. Start again.',
        };
    }
}
