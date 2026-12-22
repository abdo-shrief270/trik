<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use Modules\Channels\Application\Identities;
use Modules\Contacts\Application\ContactDirectory;
use Modules\WhatsApp\Application\MessageHistory;

/**
 * The inbox search (#69): customers whose name or phone matches (Contacts), and customers whose messages contain the
 * text (WhatsApp, the last 180 days, at least 3 letters). Index-backed on both sides; each side returns at most 200
 * customers, so the list filters a bounded set of contacts. Messenger, Instagram and website chat people (WP26) are
 * found by their name or username, and through the customer they are linked to (peopleIds: at most 200 more).
 */
final class ConversationSearch
{
    public const int LIMIT = 200;

    public const int MESSAGE_DAYS = 180;

    public function __construct(private readonly ContactDirectory $contacts, private readonly MessageHistory $messages, private readonly Identities $people) {}

    /** @return list<string> contact ids */
    public function contactIds(string $text): array
    {
        $ids = $this->contacts->search($text, self::LIMIT);

        if (mb_strlen(trim($text)) >= 3) {
            $ids = [...$ids, ...$this->contacts->idsForPhones($this->messages->searchContactPhones($text, self::MESSAGE_DAYS, self::LIMIT))];
        }

        return array_values(array_unique($ids));
    }

    /**
     * The other channels' people the search finds: by name or username, or linked to one of the customers found.
     *
     * @param  list<string>  $contactIds  contactIds() of the same text
     * @return list<string> identity ids
     */
    public function peopleIds(string $text, array $contactIds): array
    {
        return $this->people->search($text, $contactIds, self::LIMIT);
    }
}
