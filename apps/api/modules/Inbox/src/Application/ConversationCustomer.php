<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Http\Problem;
use Modules\Channels\Application\Identities;
use Modules\Inbox\Infrastructure\Models\Conversation;

/**
 * The customer of a conversation: the contact on WhatsApp; on Messenger, Instagram or the website chat, the customer
 * someone on the team linked the person to (WP26), or none yet.
 */
final class ConversationCustomer
{
    public function __construct(private readonly Identities $identities) {}

    public function of(Conversation $conversation): ?string
    {
        if ($conversation->contact_id !== null) {
            return $conversation->contact_id;
        }

        return $conversation->identity_id === null ? null : $this->identities->linkedContact($conversation->identity_id);
    }

    public function require(Conversation $conversation): string
    {
        return $this->of($conversation) ?? throw Problem::conflict('conversation-not-linked', 'This person is not linked to a customer yet. Link them first.');
    }
}
