<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Inbound;

/**
 * Meta's `message_template_status_update` (#52): a template of the WABA was approved, rejected, paused, disabled…
 * Account-level: it names the WABA, not a phone number.
 */
final readonly class TemplateStatusUpdate implements InboundEvent
{
    public function __construct(
        public string $wabaId,
        public ?string $templateId,
        public string $name,
        public ?string $language,
        public string $event,
        public ?string $reason = null,
    ) {}

    public function phoneNumberId(): string
    {
        return '';
    }

    /** Trik's status for Meta's event; null for events that don't change it (e.g. a category update). */
    public function status(): ?string
    {
        return match (strtoupper($this->event)) {
            'APPROVED', 'REINSTATED' => 'approved',
            'REJECTED' => 'rejected',
            'PENDING' => 'pending',
            'PAUSED' => 'paused',
            'DISABLED', 'PENDING_DELETION' => 'disabled',
            'FLAGGED' => 'flagged',
            'IN_APPEAL' => 'in_appeal',
            default => null,
        };
    }
}
