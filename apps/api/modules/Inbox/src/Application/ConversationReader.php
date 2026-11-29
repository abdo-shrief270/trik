<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Infrastructure\Models\Conversation;

/** Read access to conversations for other modules (active workspace only). */
final class ConversationReader
{
    public function __construct(private readonly ContactDirectory $contacts) {}

    /** @return array{id: string, status: string, unread_count: int, last_message_at: string, last_message_direction: string}|null */
    public function forPhone(string $digits): ?array
    {
        $contact = $this->contacts->idForPhone($digits);
        $c = $contact === null ? null : Conversation::query()->where('contact_id', $contact)->orderByDesc('last_message_at')->first();

        return $c === null ? null : [
            'id' => $c->id,
            'status' => $c->status->value,
            'unread_count' => (int) $c->unread_count,
            'last_message_at' => $c->last_message_at->toIso8601String(),
            'last_message_direction' => (string) $c->last_message_direction,
        ];
    }
}
