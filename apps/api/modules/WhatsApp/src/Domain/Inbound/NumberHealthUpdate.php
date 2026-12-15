<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Inbound;

/**
 * Meta's account-level number events (#54): `phone_number_quality_update` (quality and messaging limit moved) and
 * `account_update` (restrictions, violations, bans), `phone_number_name_update` (display name review). The number is
 * named by its display phone number, or not at all (the whole WABA).
 */
final readonly class NumberHealthUpdate implements InboundEvent
{
    /** @param list<string> $policyFlags */
    public function __construct(
        public string $wabaId,
        public string $field,
        public ?string $displayPhoneNumber,
        public string $event,
        public ?string $messagingTier = null,
        public ?string $qualityRating = null,
        public ?string $nameStatus = null,
        public array $policyFlags = [],
    ) {}

    public function phoneNumberId(): string
    {
        return '';
    }
}
