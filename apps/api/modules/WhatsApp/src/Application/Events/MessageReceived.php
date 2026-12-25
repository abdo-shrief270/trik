<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Events;

use Modules\WhatsApp\Domain\Inbound\InboundMessage;

/** A customer sent a message to a connected number. Emitted once per message (duplicates are dropped). */
final readonly class MessageReceived
{
    public function __construct(
        public string $workspaceId,
        public string $numberId,
        public string $messageId,
        public InboundMessage $message,
    ) {}

    /** When the customer wrote it, by WhatsApp's clock (never ahead of ours: an absurd time must not outrank every later answer); null when it didn't say. */
    public function writtenAt(): ?int
    {
        return $this->message->timestamp > 0 ? min($this->message->timestamp, now()->getTimestamp()) : null;
    }
}
