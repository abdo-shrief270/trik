<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Onboarding;

/** What a finished onboarding gives Trik: the number's ids and the credentials to use it (stored encrypted). */
final readonly class OnboardedNumber
{
    /** @param array<string, string> $credentials */
    public function __construct(
        public string $externalId,
        public ?string $wabaId,
        public ?string $displayPhoneNumber,
        public array $credentials,
    ) {}
}
