<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Privacy\PersonalDataMask;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\ContactFlags;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\MessageCosts\Application\FreeAllowance;

/** The API shape of conversations, with their contacts and tags loaded in one query each. */
final class ConversationPresenter
{
    public function __construct(
        private readonly ContactDirectory $contacts,
        private readonly ConversationTags $tags,
        private readonly ContactFlags $flags,
        private readonly FreeAllowance $allowance,
    ) {}

    /**
     * @param  list<Conversation>  $conversations
     * @return list<array<string, mixed>>
     */
    public function many(array $conversations): array
    {
        $contacts = $this->contacts->find(array_map(fn (Conversation $c): string => $c->contact_id, $conversations));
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

        return array_map(fn (Conversation $c): array => [
            'id' => $c->id,
            'status' => $c->status->value,
            'contact' => $contacts[$c->contact_id] ?? ['id' => $c->contact_id, 'name' => null, 'phone' => null, 'blocked' => false, 'flags' => []],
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
            'window' => self::window($c, $c->number_id === null ? null : ($tiers[$c->number_id]['remaining'] ?? null)),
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

    /** @return array<string, mixed> */
    public function one(Conversation $conversation): array
    {
        return $this->many([$conversation])[0];
    }
}
