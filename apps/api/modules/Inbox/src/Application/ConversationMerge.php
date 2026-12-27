<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Infrastructure\Models\Conversation;
use stdClass;

/**
 * The inbox's part of merging two customers (#273, #236 merge conversations): one conversation per customer, so when
 * both had one, the source's is folded into the target's inside the merge's transaction: its notes, mentions and tags
 * move, the summary combines (unread counts add up, the newer last message wins, open if either was open, the target's
 * assignee and team unless it had none), then the source's row is deleted (its snapshot kept for the undo). Messages
 * are never copied: they stay in the channel's log under each phone, and the conversation reads every phone of the
 * customer (ContactDirectory::phonesOf). When only the source had a conversation it moves to the target with its
 * contact. Other modules move their own rows (ContactMergeStep), before finish() deletes the source's row.
 */
final class ConversationMerge
{
    public function __construct(private readonly TenantContext $tenant, private readonly Realtime $realtime, private readonly BadgeCounts $badges) {}

    /**
     * Step one: what happens to the two customers' conversations. Moves a lone conversation; for two, folds the
     * source's summary, notes, mentions and tags into the target's (the row itself goes in finish()).
     *
     * @return array{mode: 'none'}|array{mode: 'moved', from: string}|array{mode: 'folded', from: string, into: string, snapshot: string, notes: list<string>, mentions: list<string>, tags: list<string>, source_tags: list<string>, unread: int}
     */
    public function fold(string $sourceContactId, string $targetContactId): array
    {
        $ws = $this->tenant->require();
        $rows = DB::select('select id, contact_id from inbox_conversations where workspace_id = ?::uuid and contact_id in (?::uuid, ?::uuid) for update', [$ws, $sourceContactId, $targetContactId]);
        $from = null;
        $into = null;
        foreach ($rows as $row) {
            $row->contact_id === $sourceContactId ? $from = (string) $row->id : $into = (string) $row->id;
        }
        if ($from === null) {
            return ['mode' => 'none'];
        }
        if ($into === null) {
            DB::update('update inbox_conversations set contact_id = ?::uuid, updated_at = now() where id = ?::uuid', [$targetContactId, $from]);
            $this->notify($from, null);

            return ['mode' => 'moved', 'from' => $from];
        }

        $snapshot = (string) DB::selectOne('select row_to_json(c)::text as j from inbox_conversations c where c.id = ?::uuid', [$from])->j;
        $unread = (int) DB::selectOne('select unread_count as n from inbox_conversations where id = ?::uuid', [$from])->n;
        DB::update(<<<'SQL'
            update inbox_conversations t set
                unread_count = t.unread_count + s.unread_count,
                status = case when s.status = 'open' or t.status = 'open' then 'open' else 'closed' end,
                closed_at = case when s.status = 'open' or t.status = 'open' then null else greatest(t.closed_at, s.closed_at) end,
                assignee_id = coalesce(t.assignee_id, s.assignee_id),
                team_id = coalesce(t.team_id, s.team_id),
                number_id = case when s.last_inbound_at > coalesce(t.last_inbound_at, '-infinity') then coalesce(s.number_id, t.number_id) else coalesce(t.number_id, s.number_id) end,
                last_inbound_at = greatest(t.last_inbound_at, s.last_inbound_at),
                ad_referral_at = greatest(t.ad_referral_at, s.ad_referral_at),
                free_until = greatest(t.free_until, s.free_until),
                free_until_at = greatest(t.free_until_at, s.free_until_at),
                awaiting_since = least(t.awaiting_since, s.awaiting_since),
                first_reply_at = least(t.first_reply_at, s.first_reply_at),
                last_reply_at = greatest(t.last_reply_at, s.last_reply_at),
                last_message_direction = case when s.last_message_at > t.last_message_at then s.last_message_direction else t.last_message_direction end,
                last_message_type = case when s.last_message_at > t.last_message_at then s.last_message_type else t.last_message_type end,
                last_message_preview = case when s.last_message_at > t.last_message_at then s.last_message_preview else t.last_message_preview end,
                last_message_automatic = case when s.last_message_at > t.last_message_at then s.last_message_automatic else t.last_message_automatic end,
                last_message_at = greatest(t.last_message_at, s.last_message_at),
                updated_at = now()
            from inbox_conversations s
            where t.id = ?::uuid and s.id = ?::uuid
            SQL, [$into, $from]);
        $notes = $this->ids(DB::select('update inbox_notes set conversation_id = ?::uuid where conversation_id = ?::uuid returning id', [$into, $from]));
        $mentions = $this->ids(DB::select('update inbox_mentions set conversation_id = ?::uuid where conversation_id = ?::uuid returning id', [$into, $from]));
        // the source's own tags go with its row (cascade): kept to put back on undo
        $sourceTags = $this->ids(DB::select('select tag_id as id from inbox_conversation_tags where conversation_id = ?::uuid', [$from]));
        $tags = $this->ids(DB::select(
            'insert into inbox_conversation_tags (conversation_id, tag_id, workspace_id, created_at)'
            .' select ?::uuid, tag_id, workspace_id, now() from inbox_conversation_tags where conversation_id = ?::uuid'
            .' on conflict do nothing returning tag_id as id',
            [$into, $from],
        ));

        return ['mode' => 'folded', 'from' => $from, 'into' => $into, 'snapshot' => $snapshot, 'notes' => $notes, 'mentions' => $mentions, 'tags' => $tags, 'source_tags' => $sourceTags, 'unread' => $unread];
    }

    /** Step two, after the other modules moved their rows: deletes the folded conversation's row. */
    /** @param array<string, mixed> $folded fold()'s result */
    public function finish(array $folded): void
    {
        if (($folded['mode'] ?? null) !== 'folded') {
            return;
        }
        DB::delete('delete from inbox_conversations where id = ?::uuid', [(string) $folded['from']]);
        $this->notify((string) $folded['into'], (string) $folded['from']);
    }

    /**
     * Undo, step one (before the other modules put their rows back): the folded conversation comes back from its
     * snapshot; a moved one goes back to its contact.
     *
     * @param  array<string, mixed>  $folded  fold()'s result
     */
    public function restore(string $sourceContactId, array $folded): void
    {
        $mode = $folded['mode'] ?? 'none';
        if ($mode === 'moved') {
            DB::update('update inbox_conversations set contact_id = ?::uuid, updated_at = now() where id = ?::uuid', [$sourceContactId, (string) $folded['from']]);
            $this->notify((string) $folded['from'], null);

            return;
        }
        if ($mode !== 'folded') {
            return;
        }
        $from = (string) $folded['from'];
        $into = (string) $folded['into'];
        DB::statement('insert into inbox_conversations select * from json_populate_record(null::inbox_conversations, ?::json) on conflict (id) do nothing', [(string) $folded['snapshot']]);
        DB::update('update inbox_notes set conversation_id = ?::uuid where conversation_id = ?::uuid and id = any(?::uuid[])', [$from, $into, self::array($folded['notes'] ?? [])]);
        DB::update('update inbox_mentions set conversation_id = ?::uuid where conversation_id = ?::uuid and id = any(?::uuid[])', [$from, $into, self::array($folded['mentions'] ?? [])]);
        DB::delete('delete from inbox_conversation_tags where conversation_id = ?::uuid and tag_id = any(?::uuid[])', [$into, self::array($folded['tags'] ?? [])]);
        DB::statement(
            'insert into inbox_conversation_tags (conversation_id, tag_id, workspace_id, created_at)'
            .' select ?::uuid, t.id, t.workspace_id, now() from inbox_tags t where t.id = any(?::uuid[]) on conflict do nothing',
            [$from, self::array($folded['source_tags'] ?? [])],
        );
        DB::update('update inbox_conversations set unread_count = greatest(0, unread_count - ?), updated_at = now() where id = ?::uuid', [(int) ($folded['unread'] ?? 0), $into]);
        $this->notify($into, null);
        $this->notify($from, null);
    }

    private function notify(string $conversationId, ?string $merged): void
    {
        $ws = $this->tenant->require();
        $conversation = Conversation::query()->find($conversationId);
        $events = $conversation === null ? [] : [ManageConversation::event($conversation)];
        if ($merged !== null) {
            $events[] = ['channel' => Channels::inbox($ws), 'data' => ['type' => 'conversation.merged', 'id' => $merged, 'into' => $conversationId]];
        }
        DB::afterCommit(function () use ($events): void {
            $this->realtime->publish($events);
            $this->badges->push();
        });
    }

    /**
     * @param  array<int, stdClass>  $rows
     * @return list<string>
     */
    private function ids(array $rows): array
    {
        return array_values(array_map(fn (stdClass $r): string => (string) $r->id, $rows));
    }

    private static function array(mixed $ids): string
    {
        $ids = is_array($ids) ? array_filter($ids, fn (mixed $id): bool => is_string($id) && preg_match('/^[0-9a-f-]{36}$/', $id) === 1) : [];

        return '{'.implode(',', $ids).'}';
    }
}
