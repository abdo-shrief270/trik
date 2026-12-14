<?php

declare(strict_types=1);

namespace Modules\Inbox\Application\Events;

/** One conversation that got customer messages in a batch (see CustomersWrote). */
final readonly class CustomerWrote
{
    public function __construct(
        public string $conversationId,
        public string $contactId,
        public ?string $numberId,
        /** The newest customer message of the batch (its id makes automatic answers idempotent). */
        public string $messageId,
        public ?string $text,
        /** `new` (first message), `reopened` (it was closed) or null (it was already open). */
        public ?string $opened,
    ) {}
}
