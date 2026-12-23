<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Privacy\PersonalDataMask;
use Modules\Channels\Application\ChannelReplies;
use Modules\Channels\Application\Identities;
use Modules\Channels\Domain\Channel;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\ContactFlags;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\MessageCosts\Application\FreeAllowance;
use Modules\Orders\Application\ConversationOrders;

/** The API shape of conversations, with their contacts and tags loaded in one query each. */
final class ConversationPresenter
{
    public function __construct(
        private readonly ContactDirectory $contacts,
        private readonly ConversationTags $tags,
        private readonly ContactFlags $flags,
        private readonly FreeAllowance $allowance,
        private readonly Identities $identities,
        private readonly ConversationOrders $orders,
    ) {}

    /**
     * @param  list<Conversation>  $conversations
     * @return list<array<string, mixed>>
     */
    public function many(array $conversations): array
    {
        // Messenger, Instagram and website chat people (WP26): one query for the page, and the customers they are linked to
        $identities = $this->identities->forIds(array_values(array_filter(array_map(fn (Conversation $c): ?string => $c->identity_id, $conversations))));
        $contacts = $this->contacts->find(array_values(array_filter([
            ...array_map(fn (Conversation $c): ?string => $c->contact_id, $conversations),
            ...array_map(fn (array $i): ?string => $i['contact_id'], array_values($identities)),
        ])));
        // blocked (#72) and risk flags (#79): two queries for the page
        foreach ($this->flags->forContacts(array_keys($contacts)) as $id => $flags) {
            $contacts[$id] = [...$contacts[$id], ...$flags];
        }
        $reveal = PersonalDataMask::reveals(); // #85: phones masked without contacts.pii.view
        foreach ($contacts as $id => $contact) {
            $contacts[$id]['phone'] = PersonalDataMask::phone($contact['phone'], $reveal);
        }
        $tags = $this->tags->forConversations(array_map(fn (Conversation $c): string => $c->id, $conversations));
        // the free service tier left on each conversation's number this month (#135): one query for the page
        $numbers = array_values(array_unique(array_filter(array_map(fn (Conversation $c): ?string => $c->number_id, $conversations))));
        $tiers = $conversations === [] ? [] : $this->allowance->forNumbers($conversations[0]->workspace_id, $numbers);

        // the customer's open order on each row (W1), for people who see orders: one query for the page
        $showOrders = $this->orders->visible();
        $orders = $showOrders ? $this->orders->forContacts(array_keys($contacts)) : [];

        return array_map(fn (Conversation $c): array => [
            'id' => $c->id,
            'channel' => $c->channel,
            'status' => $c->status->value,
            'contact' => self::contact($c, $contacts, $identities),
            'identity' => $c->identity_id === null ? null : ($identities[$c->identity_id] ?? null),
            'assignee_id' => $c->assignee_id,
            'assignment_source' => $c->assignment_source,
            'team_id' => $c->team_id,
            'number_id' => $c->number_id,
            'unread_count' => $c->unread_count,
            'last_message' => [
                'at' => $c->last_message_at->toIso8601String(),
                'direction' => $c->last_message_direction,
                'type' => $c->last_message_type,
                'preview' => $c->last_message_preview,
                'automatic' => $c->last_message_automatic,
            ],
            'last_inbound_at' => $c->last_inbound_at?->toIso8601String(),
            'window' => $c->channel === 'whatsapp'
                ? self::window($c, $c->number_id === null ? null : ($tiers[$c->number_id]['remaining'] ?? null))
                : self::channelWindow($c),
            'priority' => $c->priority->value,
            'tags' => $tags[$c->id] ?? [],
            'snoozed_until' => $c->snoozed_until?->toIso8601String(),
            'snoozed_by' => $c->snoozed_by,
            // the response-time target of the current wait (#231)
            'response' => [
                'awaiting_since' => $c->awaiting_since?->toIso8601String(),
                'due_at' => $c->awaiting_since === null ? null : $c->response_due_at?->toIso8601String(),
                'overdue' => $c->overdue(),
                'breached_at' => $c->awaiting_since === null ? null : $c->response_breached_at?->toIso8601String(),
            ],
            ...($showOrders ? ['order' => $orders[self::contactId($c, $identities) ?? ''] ?? null] : []),
            'closed_at' => $c->closed_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
        ], $conversations);
    }

    /**
     * The 24-hour window (#60) and whether a reply now is free (#135): inside a free entry point, or inside the window
     * while the number has free service messages left this month.
     *
     * @return array<string, mixed>
     */
    public static function window(Conversation $c, ?int $freeTierRemaining): array
    {
        $window = $c->window()->toArray();
        $reason = match (true) {
            $window['free_until'] !== null => 'entry_point',
            $window['open'] && $freeTierRemaining !== null && $freeTierRemaining > 0 => 'free_tier',
            default => null,
        };

        return [...$window, 'free_reply' => $reason !== null, 'free_reason' => $reason, 'free_tier_remaining' => $freeTierRemaining];
    }

    /**
     * The customer: WhatsApp's contact, or the customer a channel person is linked to; a person not linked yet shows
     * their name only (no id, no phone).
     *
     * @param  array<string, array<string, mixed>>  $contacts
     * @param  array<string, array{id: string, channel: string, account_id: string, name: string|null, username: string|null, contact_id: string|null, suggested_contact_id: string|null}>  $identities
     * @return array<string, mixed>
     */
    private static function contact(Conversation $c, array $contacts, array $identities): array
    {
        $identity = $c->identity_id === null ? null : ($identities[$c->identity_id] ?? null);
        $id = self::contactId($c, $identities);
        if ($id !== null) {
            return $contacts[$id] ?? ['id' => $id, 'name' => null, 'phone' => null, 'blocked' => false, 'flags' => []];
        }

        return ['name' => $identity['name'] ?? $identity['username'] ?? null, 'phone' => null, 'blocked' => false, 'flags' => []];
    }

    /**
     * The conversation's customer: its own, or the one its Messenger, Instagram or website chat person is linked to.
     *
     * @param  array<string, array{id: string, channel: string, account_id: string, name: string|null, username: string|null, contact_id: string|null, suggested_contact_id: string|null}>  $identities
     */
    private static function contactId(Conversation $c, array $identities): ?string
    {
        return $c->contact_id ?? ($c->identity_id === null ? null : ($identities[$c->identity_id]['contact_id'] ?? null));
    }

    /**
     * Messenger and Instagram: 24 hours, then the human agent tag up to 7 days when allowed; the website chat is always
     * open. Never free or paid: those are WhatsApp's.
     *
     * @return array<string, mixed>
     */
    public static function channelWindow(Conversation $c): array
    {
        $window = ChannelReplies::windowFor(Channel::from($c->channel), $c->last_inbound_at?->toDateTimeImmutable())->toArray();

        return [...$window, 'free_until' => null, 'entry' => null, 'free_reply' => false, 'free_reason' => null, 'free_tier_remaining' => null];
    }

    /** @return array<string, mixed> */
    public function one(Conversation $conversation): array
    {
        return $this->many([$conversation])[0];
    }
}
