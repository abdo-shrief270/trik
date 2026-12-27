<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Application\Events\FreeEntryWindowsSeen;

/**
 * Writes the end of the free time after an ad, as Meta says it in the status of a message (`conversation.expiration_timestamp`), over the 72 hours
 * that RecordConversationActivity starts with: Meta keeps it open for up to 7 days and doesn't say what ends it sooner.
 *
 * Statuses come late and out of order, so the message's own time decides: nothing older than the message that said the last end, and nothing from
 * before the ad the customer came from last (that window is over, or its end is not this one's). An end that is known already writes nothing.
 *
 * One statement per batch with such a status, none for any other, after the commit: it must not wait for another worker while it holds what the
 * batch locked. Killed right in between, the next message's status says it again.
 */
final class RecordFreeWindows
{
    public function handle(FreeEntryWindowsSeen $event): void
    {
        $rows = [];
        foreach ($event->windows as $phone => $w) {
            $rows[] = ['phone' => (string) $phone, ...$w];
        }
        DB::afterCommit(fn () => rescue(fn () => DB::affectingStatement(<<<'SQL'
            with k as materialized (
                -- arrays, not joins: PostgreSQL would read all of the shop's contacts for a handful of numbers it can't count beforehand
                select coalesce(merged_into_id, id) as contact_id, phone from contacts_contacts where workspace_id = ?::uuid and phone = any(?::text[])
            ), talks as materialized (
                select id, contact_id from inbox_conversations where workspace_id = ?::uuid and contact_id = any(array(select contact_id from k))
            ), said as materialized (
                -- a merged customer's numbers have one conversation: the newest message of any of them
                select distinct on (t.id) t.id, to_timestamp(v.until) as until, to_timestamp(v.at) as at
                from jsonb_to_recordset(?::jsonb) as v (phone text, until bigint, at bigint) join k on k.phone = v.phone join talks t on t.contact_id = k.contact_id
                order by t.id, v.at desc
            ), locked as materialized (
                select c.id, s.until, s.at from inbox_conversations c join said s on s.id = c.id
                where c.free_until is distinct from s.until and s.at >= coalesce(c.free_until_at, '-infinity') and s.at >= coalesce(c.ad_referral_at, '-infinity')
                order by c.contact_id for update of c -- as a batch of messages does (RecordConversationActivity)
            )
            update inbox_conversations c set free_until = l.until, free_until_at = l.at from locked l where c.id = l.id
            SQL, [$event->workspaceId, '{'.implode(',', array_column($rows, 'phone')).'}', $event->workspaceId, json_encode($rows, JSON_THROW_ON_ERROR)])));
    }
}
