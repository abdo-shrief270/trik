<?php

declare(strict_types=1);

namespace Modules\Channels\Domain\Meta;

/**
 * A Messenger or Instagram message from a Meta webhook, normalised. `customerId` is the person's Page-scoped (PSID)
 * or Instagram-scoped (IGSID) id; `echo` marks a message the business sent (from Trik, Meta's own inbox or another
 * app), whose customer is the recipient.
 */
final readonly class InboundMessage
{
    /** @param array<string, mixed> $body what the API shows as `content` (text, attachments, story, reply_to, postback) */
    public function __construct(
        public string $mid,
        public string $customerId,
        public bool $echo,
        public string $type,
        public array $body,
        public int $timestamp,
    ) {}

    public function preview(): ?string
    {
        $text = $this->body['text'] ?? null;

        return is_string($text) && $text !== '' ? $text : null;
    }
}
