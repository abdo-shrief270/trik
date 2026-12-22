<?php

declare(strict_types=1);

namespace Modules\Channels\Domain\Meta;

/**
 * Meta's answer to a private reply (#254): the message id, and the recipient's id on the account (`recipient_id`: on a
 * Facebook Page the commenter's Page-scoped id, the id Messenger knows them by; on Instagram their Instagram-scoped id).
 * The recipient is null when Meta leaves it out.
 */
final readonly class PrivateReplySent
{
    public function __construct(public string $messageId, public ?string $recipientId) {}
}
