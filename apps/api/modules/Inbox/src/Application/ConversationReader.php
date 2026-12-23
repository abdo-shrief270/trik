<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Inbox\Infrastructure\Models\Note;

/** Read access to conversations for other modules (active workspace only). */
final class ConversationReader
{
    public function __construct(private readonly ContactDirectory $contacts, private readonly TenantContext $tenant) {}

    /** The customer (contact id) of a conversation of the active workspace, or null. */
    public function contactOf(string $conversationId): ?string
    {
        $id = Conversation::query()->whereKey($conversationId)->value('contact_id');

        return $id === null ? null : (string) $id;
    }

    /** The channel of a conversation of the active workspace (`whatsapp`, `messenger`, `instagram`, `webchat`), or null. */
    public function channelOf(string $conversationId): ?string
    {
        $channel = Conversation::query()->whereKey($conversationId)->value('channel');

        return $channel === null ? null : (string) $channel;
    }

    /** How many of a person's messages the team hasn't seen (the website chat's "Seen", A15). */
    public function unreadForIdentity(string $identityId): int
    {
        return (int) Conversation::query()->where('identity_id', $identityId)->value('unread_count');
    }

    /** The teammate a customer's newest open conversation belongs to, or null. */
    public function assigneeForContact(string $contactId): ?string
    {
        $id = Conversation::query()->where('contact_id', $contactId)->where('status', 'open')->orderByDesc('last_message_at')->value('assignee_id');

        return is_string($id) ? $id : null;
    }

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

    /**
     * May the business send a free-form message to this customer now (the 24-hour window, #60), and from which
     * number did they last write. Closed when there is no conversation yet.
     *
     * @return array{open: bool, number_id: string|null}
     */
    public function windowForContact(string $contactId): array
    {
        $c = Conversation::query()->where('contact_id', $contactId)->orderByDesc('last_inbound_at')->first();

        return ['open' => $c !== null && $c->window()->allowsFreeForm(), 'number_id' => $c?->number_id];
    }

    /**
     * The conversations of these contacts (one per customer today), newest activity first, in one query.
     *
     * @param  list<string>  $contactIds
     * @return array<string, list<array{id: string, status: string, unread_count: int, last_message_at: string, last_inbound_at: string|null}>>
     */
    public function forContacts(array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }
        $out = [];
        foreach (Conversation::query()->whereIn('contact_id', array_values(array_unique($contactIds)))->orderByDesc('last_message_at')->get() as $c) {
            $out[(string) $c->contact_id][] = [
                'id' => $c->id,
                'status' => $c->status->value,
                'unread_count' => (int) $c->unread_count,
                'last_message_at' => $c->last_message_at->toIso8601String(),
                'last_inbound_at' => $c->last_inbound_at?->toIso8601String(),
            ];
        }

        return $out;
    }

    /**
     * The customer of each conversation, in one query (the notifications feed names them when it is read); unknown ids
     * are left out.
     *
     * @param  list<string>  $conversationIds
     * @return array<string, string> conversation id => contact id
     */
    public function contactsOf(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }
        $out = [];
        foreach (Conversation::query()->whereIn('id', array_values(array_unique($conversationIds)))->whereNotNull('contact_id')->get(['id', 'contact_id']) as $c) {
            $out[$c->id] = (string) $c->contact_id;
        }

        return $out;
    }

    /**
     * The tags on each customer's conversations (W10: the customers list shows them), in one query; customers without
     * tags are left out.
     *
     * @param  list<string>  $contactIds
     * @return array<string, list<string>> contact id => tag ids
     */
    public function tagIdsForContacts(array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('inbox_conversation_tags as t')->join('inbox_conversations as c', 'c.id', '=', 't.conversation_id')
            ->whereIn('c.contact_id', array_values(array_unique($contactIds)))->orderBy('t.tag_id')->distinct()->get(['c.contact_id', 't.tag_id']) as $r) {
            $out[(string) $r->contact_id][] = (string) $r->tag_id;
        }

        return $out;
    }

    /**
     * A contact's conversation milestones for the contact timeline (#77): opened (first message) and, while it is
     * closed, closed. One query; the conversation is the event's id.
     *
     * @param  array{0: CarbonImmutable, 1: string}|null  $before  (at, id) of the last event already shown
     * @return list<array{id: string, type: string, at: CarbonImmutable, actor_id: null, data: array<string, mixed>}>
     */
    public function activityForContact(string $contactId, ?array $before, int $limit): array
    {
        $events = [];
        // rows, not models: the times keep their microseconds (the cursor compares them)
        foreach (Conversation::query()->where('contact_id', $contactId)->toBase()->get(['id', 'created_at', 'closed_at']) as $row) {
            $id = (string) $row->id;
            foreach (['conversation_opened' => $row->created_at, 'conversation_closed' => $row->closed_at] as $type => $at) {
                if (is_string($at)) {
                    $events[] = ['id' => $id, 'type' => $type, 'at' => CarbonImmutable::parse($at)->utc(), 'actor_id' => null, 'data' => ['conversation_id' => $id]];
                }
            }
        }
        if ($before !== null) {
            $events = array_values(array_filter($events, fn (array $e): bool => $e['at'] < $before[0] || ($e['at']->equalTo($before[0]) && strcmp($e['id'], $before[1]) < 0)));
        }
        usort($events, fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

        return array_slice($events, 0, $limit);
    }

    /**
     * The internal notes (#62) on a contact's conversations, for the contact timeline (#77): one query, newest first,
     * keyset on (created_at, id). The text is cut to a 200-character preview. Filtered by the active workspace as well as
     * row-level security (defence in depth).
     *
     * @param  array{0: CarbonImmutable, 1: string}|null  $before
     * @return list<array{id: string, type: string, at: CarbonImmutable, actor_id: string|null, data: array<string, mixed>}>
     */
    public function notesForContact(string $contactId, ?array $before, int $limit): array
    {
        $rows = DB::select(
            'select n.id, n.conversation_id, n.author_id, left(n.body, 200) as preview, n.created_at from inbox_notes n'
            .' join inbox_conversations c on c.id = n.conversation_id and c.workspace_id = n.workspace_id'
            .' where n.workspace_id = ?::uuid and c.workspace_id = ?::uuid and c.contact_id = ?::uuid'
            .($before !== null ? ' and (n.created_at, n.id) < (?::timestamptz, ?::uuid)' : '')
            .' order by n.created_at desc, n.id desc limit ?',
            [$workspace = $this->tenant->require(), $workspace, $contactId, ...($before !== null ? [$before[0]->format('Y-m-d H:i:s.uP'), $before[1]] : []), $limit],
        );

        return array_values(array_map(function (object $row): array {
            $r = get_object_vars($row);

            return [
                'id' => (string) $r['id'],
                'type' => 'note',
                'at' => CarbonImmutable::parse((string) $r['created_at'])->utc(),
                'actor_id' => (string) $r['author_id'] === Note::AI_AGENT_AUTHOR ? null : (string) $r['author_id'], // the AI agent is no team member
                'data' => ['conversation_id' => (string) $r['conversation_id'], 'preview' => (string) $r['preview']], ];
        }, $rows));
    }

    /**
     * Contacts inside a free entry point now (Meta's free window after answering a customer who came from an ad), for
     * a campaign's cost estimate (#125). At most $limit, newest windows first.
     *
     * @return list<string> contact ids
     */
    public function freeEntryContacts(int $limit = 5000): array
    {
        return array_values(Conversation::query()->where('free_until', '>', now())->orderByDesc('free_until')->limit($limit)
            ->pluck('contact_id')->filter()->map(fn (mixed $id): string => (string) $id)->unique()->values()->all());
    }
}
