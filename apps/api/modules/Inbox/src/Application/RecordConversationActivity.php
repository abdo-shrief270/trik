<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Database\Kept;
use App\Support\Queue\BatchJobs;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\Inbox\Application\Events\CustomerWrote;
use Modules\Inbox\Domain\MessagingWindow;
use Modules\WhatsApp\Application\Events\LoggedMessage;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Domain\Direction;

/**
 * Keeps one conversation per customer up to date as messages are logged (#56).
 *
 * Runs inside the transaction that wrote the messages, with a fixed number of queries per batch:
 * contacts (2), conversations (1), and the free-entry window (1, only when the business sends).
 *  - a customer message opens (or reopens) the conversation, wakes it if snoozed, and counts as unread;
 *  - a reply from the business marks the conversation read (not an automatic one: welcome, away);
 *  - replies go out from the number the customer last wrote to;
 *  - the response clock (#231): `awaiting_since` is the oldest customer message no person has answered; a person's
 *    reply (a message with `sentBy`) stops it, and a changed wait clears its due time for Team to set again.
 * Real-time notifications go out after commit. CustomersWrote (Team's routing, automations, the AI agent) comes when all of the batch is
 * stored, still in its transaction: what its listeners queue isn't lost when the worker is killed (BatchJobs).
 */
final class RecordConversationActivity
{
    public function __construct(private readonly ContactDirectory $contacts, private readonly Realtime $realtime, private readonly BadgeCounts $badges, private readonly BatchJobs $batch, private readonly NumberDirectory $numbers) {}

    public function handle(MessagesLogged $event): void
    {
        $byPhone = $this->summarise($event->messages);

        if ($byPhone === []) {
            return;
        }

        $contactIds = $this->contacts->resolve(array_map(fn (array $s): ?string => $s['name'], $byPhone));
        $rows = $this->upsert($event->workspaceId, $byPhone, $contactIds);

        $replied = [];
        foreach ($byPhone as $phone => $s) {
            if ($s['outbound']) {
                $replied[] = (string) $rows[$contactIds[(string) $phone]]['id'];
            }
        }
        $this->openFreeEntryWindows($replied);

        $wrote = [];
        $assignees = [];
        foreach ($byPhone as $phone => $s) {
            $r = $rows[$contactIds[(string) $phone]];
            if ($s['lastInbound'] !== null) {
                $old = $r['old_status'] ?? null;
                if (isset($r['assignee_id'])) {
                    $assignees[(string) $r['id']] = (string) $r['assignee_id'];
                }
                $wrote[] = new CustomerWrote(
                    conversationId: (string) $r['id'],
                    contactId: (string) $r['contact_id'],
                    numberId: $s['lastInbound']->numberId,
                    messageId: $s['lastInbound']->messageId,
                    text: $s['lastInbound']->preview,
                    opened: $old === null ? 'new' : ($old === 'closed' ? 'reopened' : null),
                    replyId: $s['lastInbound']->replyId,
                    phone: (string) $phone,
                );
            }
        }

        // an earlier message that WhatsApp delivered late: an open screen refetches from there, not only its newest page
        $late = [];
        foreach ($byPhone as $phone => $s) {
            $r = $rows[$contactIds[(string) $phone]];
            if ($s['firstInbound'] !== null && $r['was_last_at'] !== null && $s['firstInbound']->getTimestamp() < Carbon::parse((string) $r['was_last_at'])->getTimestamp()) {
                $late[(string) $r['id']] = $s['firstInbound']->format(DATE_ATOM);
            }
        }

        // Small on purpose: clients refetch the conversation (and its messages) from the API.
        $messages = array_map(fn (array $r): array => [
            'channel' => Channels::inbox($event->workspaceId),
            'data' => [
                'type' => 'conversation.updated',
                'id' => (string) $r['id'],
                'status' => (string) $r['status'],
                'assignee_id' => $r['assignee_id'],
                'unread_count' => (int) $r['unread_count'],
                'last_message_at' => (string) $r['last_message_at'],
                'priority' => (string) $r['priority'],
                'snoozed_until' => $r['snoozed_until'] === null ? null : (string) $r['snoozed_until'],
                'team_id' => $r['team_id'],
                ...(isset($late[(string) $r['id']]) ? ['late_message_at' => $late[(string) $r['id']]] : []),
            ],
        ], array_values($rows));

        // most messages come into a chat that is unread already: then nobody's badge changes
        $badges = in_array(true, array_column($rows, 'badges_moved'), true);
        DB::afterCommit(function () use ($messages, $badges): void {
            $this->realtime->publish([...$messages, ...($badges ? rescue($this->badges->news(...), []) : [])]);
        });
        if ($wrote !== []) {
            $this->batch->afterwards(new CustomersWrote($event->workspaceId, $wrote, $assignees));
        }
    }

    /**
     * One entry per customer: the newest message, the unread customer messages, and the
     * latest customer message (for the window and the reply-from number).
     *
     * @param  list<LoggedMessage>  $messages
     * @return array<string, array{last: LoggedMessage, inbound: int, firstInbound: ?\DateTimeInterface, lastInbound: ?LoggedMessage, adAt: ?\DateTimeInterface, outbound: bool, name: ?string, replyAt: ?\DateTimeInterface, awaitingFrom: ?\DateTimeInterface}>
     */
    private function summarise(array $messages): array
    {
        $out = [];

        foreach ($messages as $m) {
            $s = $out[$m->contactPhone] ?? ['last' => $m, 'inbound' => 0, 'firstInbound' => null, 'lastInbound' => null, 'adAt' => null, 'outbound' => false, 'name' => null, 'replyAt' => null, 'awaitingFrom' => null];

            if ($m->at >= $s['last']->at) {
                $s['last'] = $m;
            }

            if ($m->direction === Direction::Inbound) {
                $s['inbound']++;
                if ($s['firstInbound'] === null || $m->at < $s['firstInbound']) {
                    $s['firstInbound'] = $m->at;
                }
                $s['name'] ??= $m->contactName;
                if ($s['lastInbound'] === null || $m->at >= $s['lastInbound']->at) {
                    $s['lastInbound'] = $m;
                }
                if ($m->fromAd && ($s['adAt'] === null || $m->at > $s['adAt'])) {
                    $s['adAt'] = $m->at;
                }
            } else {
                $s['outbound'] = true;
                if ($m->sentBy !== null && ($s['replyAt'] === null || $m->at > $s['replyAt'])) {
                    $s['replyAt'] = $m->at; // a person answered
                }
            }

            $out[$m->contactPhone] = $s;
        }

        // the oldest customer message after the last person's reply of the batch still waits for an answer
        foreach ($messages as $m) {
            $s = $out[$m->contactPhone];
            if ($m->direction === Direction::Inbound && ($s['replyAt'] === null || $m->at > $s['replyAt']) && ($s['awaitingFrom'] === null || $m->at < $s['awaitingFrom'])) {
                $s['awaitingFrom'] = $m->at;
                $out[$m->contactPhone] = $s;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, array{last: LoggedMessage, inbound: int, firstInbound: ?\DateTimeInterface, lastInbound: ?LoggedMessage, adAt: ?\DateTimeInterface, outbound: bool, name: ?string, replyAt: ?\DateTimeInterface, awaitingFrom: ?\DateTimeInterface}>  $byPhone
     * @param  array<string, string>  $contactIds
     * @return array<string, array<string, mixed>> contact id => the conversation after the change
     */
    private function upsert(string $workspaceId, array $byPhone, array $contactIds): array
    {
        $given = [];
        $ordered = [];

        foreach ($byPhone as $phone => $s) {
            $ordered[$contactIds[(string) $phone]] = $s;
        }
        ksort($ordered); // lock rows in a stable order

        // a new conversation starts with its number's default team (#267), read through the WhatsApp module
        $teams = $this->numbers->defaultTeams(array_values(array_unique(array_map(fn (array $s): string => ($s['lastInbound'] ?? $s['last'])->numberId, $ordered))));

        foreach ($ordered as $contactId => $s) {
            $last = $s['last'];
            // a reply that is newer than every customer message marks the conversation read (an automatic one doesn't)
            $readByReply = $last->direction === Direction::Outbound && ! $last->automatic;
            $given[] = [
                'id' => (string) Str::uuid7(),
                'contact_id' => $contactId,
                'number_id' => ($s['lastInbound'] ?? $last)->numberId,
                'unread' => $readByReply ? 0 : $s['inbound'],
                'last_at' => $last->at->format(DATE_ATOM),
                'direction' => $last->direction->value,
                'type' => $last->type,
                'preview' => $last->preview === null ? null : Str::limit($last->preview, 195),
                'inbound_at' => $s['lastInbound']?->at->format(DATE_ATOM),
                'ad_at' => $s['adAt']?->format(DATE_ATOM),
                'automatic' => $last->automatic,
                'reply_at' => $s['replyAt']?->format(DATE_ATOM),
                'awaiting_from' => $s['awaitingFrom']?->format(DATE_ATOM),
                'team_id' => $teams[($s['lastInbound'] ?? $last)->numberId] ?? null,
            ];
        }

        // The wait after this batch: a reopened conversation starts a new one; a person's reply answers everything before it.
        $reopened = "c.status = 'closed' and excluded.last_inbound_at is not null";
        $awaiting = "case when {$reopened} then excluded.awaiting_since"
            .' when excluded.last_reply_at is not null and excluded.last_reply_at >= coalesce(c.awaiting_since, excluded.last_reply_at) then excluded.awaiting_since'
            .' else coalesce(c.awaiting_since, excluded.awaiting_since) end';

        $sql = <<<SQL
            insert into inbox_conversations as c (
                id, workspace_id, contact_id, number_id, status, unread_count,
                last_message_at, last_message_direction, last_message_type, last_message_preview,
                last_inbound_at, ad_referral_at, last_message_automatic, last_reply_at, first_reply_at, awaiting_since, created_at, updated_at,
                team_id
            )
            select v.id, ?::uuid, v.contact_id, v.number_id, 'open', v.unread,
                   v.last_at, v.direction, v.type, v.preview, v.inbound_at, v.ad_at, v.automatic, v.reply_at, v.reply_at, v.awaiting_from, now(), now(),
                   -- a new conversation starts with its number's default team (#267); an existing one keeps its team
                   v.team_id
            from jsonb_to_recordset(?::jsonb) as v (id uuid, contact_id uuid, number_id uuid, unread int, last_at timestamptz, direction text, type text, preview text, inbound_at timestamptz,
                ad_at timestamptz, automatic boolean, reply_at timestamptz, awaiting_from timestamptz, team_id uuid)
            order by v.contact_id
            on conflict (workspace_id, contact_id) do update set
                -- the customer writing again reopens a closed conversation (redeliveries never get here)
                status = case when excluded.last_inbound_at is not null then 'open' else c.status end,
                closed_at = case when excluded.last_inbound_at is not null then null else c.closed_at end,
                -- and wakes a snoozed one (#67)
                snoozed_until = case when excluded.last_inbound_at is not null then null else c.snoozed_until end,
                snoozed_by = case when excluded.last_inbound_at is not null then null else c.snoozed_by end,
                unread_count = case
                    when excluded.last_message_direction = 'out' and not excluded.last_message_automatic and excluded.last_message_at >= c.last_message_at then 0
                    else c.unread_count + excluded.unread_count
                end,
                -- the number they last wrote to: not an earlier message's that WhatsApp delivered late
                number_id = case when excluded.last_inbound_at is not null and (c.last_inbound_at is null or excluded.last_inbound_at >= c.last_inbound_at)
                    then excluded.number_id else coalesce(c.number_id, excluded.number_id) end,
                last_message_direction = case when excluded.last_message_at >= c.last_message_at then excluded.last_message_direction else c.last_message_direction end,
                last_message_type = case when excluded.last_message_at >= c.last_message_at then excluded.last_message_type else c.last_message_type end,
                last_message_preview = case when excluded.last_message_at >= c.last_message_at then excluded.last_message_preview else c.last_message_preview end,
                last_message_automatic = case when excluded.last_message_at >= c.last_message_at then excluded.last_message_automatic else c.last_message_automatic end,
                last_message_at = greatest(c.last_message_at, excluded.last_message_at),
                -- the response clock (#231): a reopened conversation starts a new wait
                awaiting_since = {$awaiting},
                first_reply_at = coalesce(c.first_reply_at, excluded.first_reply_at),
                last_reply_at = greatest(c.last_reply_at, excluded.last_reply_at),
                response_due_at = case when ({$awaiting}) is distinct from c.awaiting_since then null else c.response_due_at end,
                response_breached_at = case when ({$awaiting}) is distinct from c.awaiting_since then null else c.response_breached_at end,
                last_inbound_at = greatest(c.last_inbound_at, excluded.last_inbound_at),
                ad_referral_at = greatest(c.ad_referral_at, excluded.ad_referral_at),
                updated_at = now()
            returning id, contact_id, status, assignee_id, unread_count, last_message_at, priority, snoozed_until, team_id, old.status as old_status, old.last_message_at as was_last_at,
                -- what the badges count (inbox_badges_on_update)
                new.status is distinct from old.status or (new.unread_count > 0 and new.snoozed_until is null) is distinct from (old.unread_count > 0 and old.snoozed_until is null) as badges_moved
            SQL;

        $rows = [];

        foreach (Kept::select($sql, [$workspaceId, json_encode($given, JSON_THROW_ON_ERROR)]) as $row) {
            /** @var array<string, mixed> $r */
            $r = (array) $row;
            $rows[(string) $r['contact_id']] = $r;
        }

        return $rows;
    }

    /**
     * Meta's free entry point: answering within 24 hours of a customer who came from an ad makes everything free for up to
     * 7 days from the answer. 72 hours to begin with: the status of the answer has Meta's own end (RecordFreeWindows).
     * One statement, only when the batch sends something.
     *
     * @param  list<string>  $ids  conversations the business just wrote to
     */
    private function openFreeEntryWindows(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        DB::statement(sprintf(<<<'SQL'
            update inbox_conversations set free_until = now() + interval '%d hours', free_until_at = null
            where id = any(?::uuid[])
              and ad_referral_at is not null
              and ad_referral_at > now() - interval '%d hours'
              and (free_until is null or free_until < ad_referral_at)
            SQL, MessagingWindow::FREE_ENTRY_HOURS, MessagingWindow::HOURS), ['{'.implode(',', $ids).'}']);
    }
}
