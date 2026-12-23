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
        /** The button or list row the newest message chose (#66), for Automations' `button_reply` trigger. */
        public ?string $replyId = null,
        /** Whose conversation it is as the message is logged (before any automatic assignment), for their notification. */
        public ?string $assigneeId = null,
    ) {}
}
