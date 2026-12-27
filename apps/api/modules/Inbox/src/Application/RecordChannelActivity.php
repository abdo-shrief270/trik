<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Queue\BatchJobs;
use App\Support\Realtime\Realtime;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Inbox\Application\Events\AssignedCustomersWrote;

/**
 * Keeps the conversations of Messenger, Instagram and website chat people up to date (WP26): one conversation per
 * person on an account (`identity_id`), with the same rules as WhatsApp's (RecordConversationActivity): a customer
 * message opens or reopens it, wakes it if snoozed and counts as unread; a person's reply marks it read and stops the
 * response clock. One statement per batch, inside the transaction that wrote the messages; real time and the badges
 * after commit. WhatsApp's own upsert (the webhook drain) is untouched.
 *
 * Not for these channels yet: Team's automatic assignment and auto messages (CustomersWrote is WhatsApp's), and
 * automations: they send on WhatsApp. AssignedCustomersWrote only tells whose conversation it is (Notifications).
 */
final class RecordChannelActivity
{
    public function __construct(private readonly Realtime $realtime, private readonly BadgeCounts $badges, private readonly BatchJobs $batch) {}

    /**
     * @param  list<ChannelActivity>  $messages
     * @return array<string, string> identity id => conversation id
     */
    public function record(string $workspaceId, array $messages): array
    {
        $byIdentity = [];
        foreach ($messages as $m) {
            $s = $byIdentity[$m->identityId] ?? ['last' => $m, 'inbound' => 0, 'lastInbound' => null, 'replyAt' => null];
            if ($m->at >= $s['last']->at) {
                $s['last'] = $m;
            }
            if ($m->direction === 'in') {
                $s['inbound']++;
                if ($s['lastInbound'] === null || $m->at >= $s['lastInbound']) {
                    $s['lastInbound'] = $m->at;
                }
            } elseif ($m->sentBy !== null && ($s['replyAt'] === null || $m->at > $s['replyAt'])) {
                $s['replyAt'] = $m->at;
            }
            $byIdentity[$m->identityId] = $s;
        }
        if ($byIdentity === []) {
            return [];
        }
        // the oldest customer message after the last person's reply of the batch still waits for an answer
        $awaiting = [];
        foreach ($messages as $m) {
            $replyAt = $byIdentity[$m->identityId]['replyAt'];
            $from = $awaiting[$m->identityId] ?? null;
            if ($m->direction === 'in' && ($replyAt === null || $m->at > $replyAt) && ($from === null || $m->at < $from)) {
                $awaiting[$m->identityId] = $m->at;
            }
        }
        ksort($byIdentity); // lock rows in a stable order

        $values = [];
        $bindings = [];
        foreach ($byIdentity as $identityId => $s) {
            $last = $s['last'];
            $readByReply = $last->direction === 'out' && ! $last->automatic;
            $values[] = '(?::uuid, ?::uuid, ?, ?::int, ?::timestamptz, ?, ?, ?, ?::timestamptz, ?::boolean, ?::timestamptz, ?::timestamptz)';
            array_push(
                $bindings,
                (string) Str::uuid7(),
                (string) $identityId,
                $last->channel,
                $readByReply ? 0 : $s['inbound'],
                $last->at->format(DATE_ATOM),
                $last->direction,
                $last->type,
                $last->preview === null ? null : Str::limit($last->preview, 195),
                self::atom($s['lastInbound']),
                $last->automatic,
                self::atom($s['replyAt']),
                self::atom($awaiting[$identityId] ?? null),
            );
        }

        $reopened = "c.status = 'closed' and excluded.last_inbound_at is not null";
        $awaiting = "case when {$reopened} then excluded.awaiting_since"
            .' when excluded.last_reply_at is not null and excluded.last_reply_at >= coalesce(c.awaiting_since, excluded.last_reply_at) then excluded.awaiting_since'
            .' else coalesce(c.awaiting_since, excluded.awaiting_since) end';

        $sql = <<<SQL
            insert into inbox_conversations as c (
                id, workspace_id, identity_id, channel, status, unread_count,
                last_message_at, last_message_direction, last_message_type, last_message_preview,
                last_inbound_at, last_message_automatic, last_reply_at, first_reply_at, awaiting_since, created_at, updated_at
            )
            select v.id, ?::uuid, v.identity_id, v.channel, 'open', v.unread,
                   v.last_at, v.direction, v.type, v.preview, v.inbound_at, v.automatic, v.reply_at, v.reply_at, v.awaiting_from, now(), now()
            from (values %s) as v (id, identity_id, channel, unread, last_at, direction, type, preview, inbound_at, automatic, reply_at, awaiting_from)
            on conflict (workspace_id, identity_id) where identity_id is not null do update set
                status = case when excluded.last_inbound_at is not null then 'open' else c.status end,
                closed_at = case when excluded.last_inbound_at is not null then null else c.closed_at end,
                snoozed_until = case when excluded.last_inbound_at is not null then null else c.snoozed_until end,
                snoozed_by = case when excluded.last_inbound_at is not null then null else c.snoozed_by end,
                unread_count = case
                    when excluded.last_message_direction = 'out' and not excluded.last_message_automatic and excluded.last_message_at >= c.last_message_at then 0
                    else c.unread_count + excluded.unread_count
                end,
                last_message_direction = case when excluded.last_message_at >= c.last_message_at then excluded.last_message_direction else c.last_message_direction end,
                last_message_type = case when excluded.last_message_at >= c.last_message_at then excluded.last_message_type else c.last_message_type end,
                last_message_preview = case when excluded.last_message_at >= c.last_message_at then excluded.last_message_preview else c.last_message_preview end,
                last_message_automatic = case when excluded.last_message_at >= c.last_message_at then excluded.last_message_automatic else c.last_message_automatic end,
                last_message_at = greatest(c.last_message_at, excluded.last_message_at),
                awaiting_since = {$awaiting},
                first_reply_at = coalesce(c.first_reply_at, excluded.first_reply_at),
                last_reply_at = greatest(c.last_reply_at, excluded.last_reply_at),
                response_due_at = case when ({$awaiting}) is distinct from c.awaiting_since then null else c.response_due_at end,
                response_breached_at = case when ({$awaiting}) is distinct from c.awaiting_since then null else c.response_breached_at end,
                last_inbound_at = greatest(c.last_inbound_at, excluded.last_inbound_at),
                updated_at = now()
            returning id, identity_id, status, assignee_id, unread_count, last_message_at, priority, snoozed_until, team_id
            SQL;

        $ids = [];
        $events = [];
        $assignees = []; // conversations with a new customer message, and whose they are
        foreach (DB::select(sprintf($sql, implode(', ', $values)), [$workspaceId, ...$bindings]) as $row) {
            /** @var array<string, mixed> $r */
            $r = (array) $row;
            $ids[(string) $r['identity_id']] = (string) $r['id'];
            if ($r['assignee_id'] !== null && ($byIdentity[(string) $r['identity_id']]['lastInbound'] ?? null) !== null) {
                $assignees[(string) $r['id']] = (string) $r['assignee_id'];
            }
            $events[] = ['channel' => Channels::inbox($workspaceId), 'data' => [
                'type' => 'conversation.updated',
                'id' => (string) $r['id'],
                'status' => (string) $r['status'],
                'assignee_id' => $r['assignee_id'],
                'unread_count' => (int) $r['unread_count'],
                'last_message_at' => (string) $r['last_message_at'],
                'priority' => (string) $r['priority'],
                'snoozed_until' => $r['snoozed_until'] === null ? null : (string) $r['snoozed_until'],
                'team_id' => $r['team_id'],
            ]];
        }

        DB::afterCommit(function () use ($events): void {
            $this->realtime->publish($events);
            $this->badges->push();
        });
        if ($assignees !== []) {
            // kept with the messages when the caller keeps what they set off (StoredJobs::with), else after the commit
            $this->batch->afterwards(new AssignedCustomersWrote($workspaceId, $assignees));
        }

        return $ids;
    }

    private static function atom(?DateTimeImmutable $at): ?string
    {
        return $at?->format(DATE_ATOM);
    }
}
