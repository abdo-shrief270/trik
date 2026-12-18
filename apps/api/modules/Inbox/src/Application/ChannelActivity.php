<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use DateTimeImmutable;

/**
 * A message of another channel than WhatsApp (Messenger, Instagram, the website chat), for the inbox (WP26): one per
 * message, from the Channels module, inside the transaction that wrote it. `direction`: `in` or `out`.
 */
final readonly class ChannelActivity
{
    public function __construct(
        public string $identityId,
        public string $channel,
        public string $direction,
        public DateTimeImmutable $at,
        public string $type,
        public ?string $preview,
        public bool $automatic = false,
        public ?string $sentBy = null,
    ) {}
}
