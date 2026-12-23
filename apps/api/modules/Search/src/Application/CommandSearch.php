<?php

declare(strict_types=1);

namespace Modules\Search\Application;

use App\Support\Features\Features;
use App\Support\Privacy\PersonalDataMask;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\OrderSearch;
use Modules\Orders\Application\OrderSnapshot;

/**
 * The command bar (M5): one search over customers, orders and conversations, in the active workspace. Each section is
 * there only when the person may see it (`contacts.contacts.view`, `orders.orders.view`, `inbox.conversations.view`)
 * and its feature is on; otherwise it is `null` (the client hides it), never an error. Every lookup is indexed and
 * bounded: customers through Contacts' name search (trigram, a definer function) and the phone prefix for people who
 * see phones; orders by number, phone prefix or the customers found; conversations are the customers' own. Phones are
 * masked for people without `contacts.pii.view`, as everywhere.
 */
final class CommandSearch
{
    public const int MAX_LIMIT = 10;

    public function __construct(
        private readonly ContactDirectory $contacts,
        private readonly ConversationReader $conversations,
        private readonly OrderSearch $orders,
    ) {}

    /**
     * @param  callable(string): bool  $allows  the person's permission check in this workspace
     * @return array{customers: list<array<string, mixed>>|null, orders: list<array<string, mixed>>|null, conversations: list<array<string, mixed>>|null}
     */
    public function search(string $workspaceId, string $text, int $limit, callable $allows): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $reveal = PersonalDataMask::reveals();
        $canContacts = $allows('contacts.contacts.view') && Features::enabled('contacts', $workspaceId);
        $canInbox = $allows('inbox.conversations.view') && Features::enabled('inbox', $workspaceId);
        $canOrders = $allows('orders.orders.view') && Features::enabled('orders', $workspaceId);

        // the customers matched (names, or a phone prefix for those who see phones): the base of all three sections
        $ids = ($canContacts || $canInbox || $canOrders) ? $this->contacts->search($text, 50) : [];
        $people = $this->contacts->find(array_slice($ids, 0, 50));
        $threads = ($canContacts || $canInbox) ? $this->conversations->forContacts(array_slice($ids, 0, $limit * 2)) : [];

        $customers = null;
        if ($canContacts) {
            $customers = [];
            foreach (array_slice($ids, 0, $limit) as $id) {
                if (isset($people[$id])) {
                    $customers[] = ['id' => $id, 'name' => $people[$id]['name'], 'phone' => PersonalDataMask::phone($people[$id]['phone'], $reveal),
                        'conversation_id' => $canInbox ? ($threads[$id][0]['id'] ?? null) : null];
                }
            }
        }

        $conversations = null;
        if ($canInbox) {
            $conversations = [];
            foreach ($ids as $id) {
                foreach ($threads[$id] ?? [] as $t) {
                    if (count($conversations) < $limit) {
                        $conversations[] = ['id' => $t['id'], 'contact_id' => $id, 'contact_name' => $people[$id]['name'] ?? null, 'status' => $t['status'],
                            'unread_count' => $t['unread_count'], 'last_message_at' => $t['last_message_at']];
                    }
                }
            }
        }

        $orders = null;
        if ($canOrders) {
            $orders = array_map(fn (OrderSnapshot $o): array => [
                'id' => $o->id, 'number' => $o->number, 'status' => $o->status->value, 'total' => $o->total, 'currency' => $o->currency,
                'customer_name' => $o->customerName, 'contact_id' => $o->contactId, 'placed_at' => $o->placedAt?->format(DATE_ATOM),
            ], $this->orders->find($text, $ids, $limit));
        }

        return ['customers' => $customers, 'orders' => $orders, 'conversations' => $conversations];
    }
}
