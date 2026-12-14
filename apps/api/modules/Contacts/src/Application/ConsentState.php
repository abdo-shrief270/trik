<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use DateTimeInterface;
use Modules\Contacts\Domain\ConsentChannel;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Contacts\Domain\ConsentStatus;

/** A contact's current consent for one channel and purpose: its newest ledger entry, or `None`. */
final readonly class ConsentState
{
    public function __construct(
        public ConsentChannel $channel,
        public ConsentPurpose $purpose,
        public ConsentStatus $status,
        public ?ConsentSource $source = null,
        public bool $attested = false,
        public ?string $actorId = null,
        public ?DateTimeInterface $changedAt = null,
    ) {}

    /** @return array{channel: string, purpose: string, status: string, source: string|null, attested: bool, actor_id: string|null, changed_at: string|null} */
    public function toApi(): array
    {
        return [
            'channel' => $this->channel->value,
            'purpose' => $this->purpose->value,
            'status' => $this->status->value,
            'source' => $this->source?->value,
            'attested' => $this->attested,
            'actor_id' => $this->actorId,
            'changed_at' => $this->changedAt?->format(DATE_ATOM),
        ];
    }
}
