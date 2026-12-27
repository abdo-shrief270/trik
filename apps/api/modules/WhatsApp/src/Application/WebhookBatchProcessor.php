<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Database\Kept;
use App\Support\Features\Features;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Events\BroadcastProgressed;
use Modules\WhatsApp\Application\Events\DeliveredMessage;
use Modules\WhatsApp\Application\Events\FreeEntryWindowsSeen;
use Modules\WhatsApp\Application\Events\LoggedMessage;
use Modules\WhatsApp\Application\Events\MessageReceived;
use Modules\WhatsApp\Application\Events\MessagesDelivered;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;
use Modules\WhatsApp\Application\Jobs\ApplyEarlyStatuses;
use Modules\WhatsApp\Application\Jobs\FetchInboundMedia;
use Modules\WhatsApp\Domain\Direction;
use Modules\WhatsApp\Domain\Inbound\InboundMessage;
use Modules\WhatsApp\Domain\Inbound\NumberHealthUpdate;
use Modules\WhatsApp\Domain\Inbound\StatusUpdate;
use Modules\WhatsApp\Domain\Inbound\TemplateStatusUpdate;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;

/**
 * Applies a batch of webhook deliveries with a fixed number of queries, whatever the batch size:
 *  - inbound messages: one de-duplication insert + one message insert
 *  - statuses: reduced to one row per message, then one UPDATE … FROM (VALUES …) per table; messages delivered for
 *    the first time go to MessagesDelivered (the cost meter: one more statement, only when some were); those without a
 *    message are kept for a moment (keepEarly: one more statement, only when there are any)
 * Must run inside the workspace and inside a transaction. Returns the events to publish
 * when it is stored (Reactions); MessagesLogged is dispatched inside the transaction (see that event).
 *
 * A message is stored at the time WhatsApp says it was written (`created_at`, whole seconds like every message), and its
 * id follows the arrival: threads, their cursors, searches and exports sort by the two, so one that WhatsApp delivers
 * late goes where it belongs and two of the same second keep the order they arrived in.
 *
 * @phpstan-type Pricing array{category: string|null, billable: bool|null, type: string|null, subtype: string|null}
 * @phpstan-type StatusRow array{number_id: string, id: string, sent: string|null, delivered: string|null, read: string|null, failed: string|null, errors: array<string, mixed>|null, pricing: Pricing|null, row: string|null}
 */
final class WebhookBatchProcessor
{
    /** Status webhooks for messages older than this are ignored (keeps partition pruning). */
    public const STATUS_WINDOW_DAYS = 30;

    /** A time further back (or ahead by minutes) is not believed: the message is stored as arriving now. WhatsApp retries for 7 days. */
    private const int OLDEST_DAYS = 30;

    public function __construct(private readonly ProviderRegistry $providers, private readonly Dispatcher $dispatcher) {}

    /**
     * @param  list<WebhookEvent>  $events
     * @return list<object>
     */
    public function process(array $events, string $workspaceId): array
    {
        $inbound = [];
        $statuses = [];
        $account = [];

        foreach ($events as $event) {
            foreach ($this->providers->webhooks($event->provider)->parse($event->payload) as $item) {
                if ($item instanceof InboundMessage) {
                    $inbound[$event->number_id.'|'.$item->messageId] = [$event->number_id, $item];
                } elseif ($item instanceof StatusUpdate) {
                    $statuses[] = [$event->number_id, $item];
                } elseif ($item instanceof TemplateStatusUpdate || $item instanceof NumberHealthUpdate) {
                    $account[] = [$event->number_id, $item];
                }
            }
        }

        if ($account !== []) {
            app(AccountEvents::class)->apply($account);
        }

        return [
            ...$this->recordInbound(array_values($inbound), $workspaceId),
            ...$this->applyStatuses($statuses, $workspaceId),
        ];
    }

    /**
     * @param  list<array{0: string, 1: InboundMessage}>  $items
     * @return list<MessageReceived>
     */
    private function recordInbound(array $items, string $workspaceId): array
    {
        if ($items === []) {
            return [];
        }

        // Oldest first, so ids (UUIDv7, monotonic) follow the order customers wrote in.
        usort($items, fn (array $a, array $b): int => $a[1]->timestamp <=> $b[1]->timestamp);

        $now = now();
        $keys = [];

        foreach ($items as [$numberId, $m]) {
            $keys[$numberId.'|'.$m->messageId] = [$numberId, $m->messageId];
        }
        ksort($keys, SORT_STRING); // in one order: two batches with the same messages never wait for each other

        // Only ids seen for the first time come back: redeliveries stop here.
        $fresh = Kept::select(<<<'SQL'
            insert into whatsapp_inbound_keys (number_id, provider_message_id, workspace_id, created_at)
            select k.number_id, k.id, ?::uuid, ?::timestamptz from unnest(?::uuid[], ?::text[]) with ordinality as k (number_id, id, place) order by k.place
            on conflict do nothing returning number_id, provider_message_id
            SQL, [$workspaceId, $now, Kept::array(array_column($keys, 0)), Kept::array(array_column($keys, 1))]);

        $isFresh = [];
        foreach ($fresh as $row) {
            $isFresh[$row->number_id.'|'.$row->provider_message_id] = true;
        }

        $rows = [];
        $events = [];
        $logged = [];
        $media = [];
        // inbound files (#65) are downloaded on the queue, never here: one job per 10 files, after the commit
        $fetch = Features::enabled('media', $workspaceId);
        $latest = $now->getTimestamp() + 300;
        $earliest = $now->getTimestamp() - self::OLDEST_DAYS * 86400;

        foreach ($items as [$numberId, $m]) {
            if (! isset($isFresh[$numberId.'|'.$m->messageId])) {
                continue;
            }

            $id = (string) Str::uuid7();
            $receivedAt = $m->timestamp > 0 && $m->timestamp <= $latest ? Carbon::createFromTimestamp($m->timestamp) : $now;
            $writtenAt = $m->timestamp >= $earliest ? $receivedAt : $now;
            $hasFile = $m->mediaId !== null && in_array($m->type, Message::MEDIA_TYPES, true);
            if ($hasFile && $fetch) {
                $media[] = ['message_id' => $id, 'created_at' => $writtenAt->format(DB::connection()->getQueryGrammar()->getDateFormat()), 'number_id' => $numberId, 'media_id' => (string) $m->mediaId,
                    'type' => $m->type, 'filename' => is_string(data_get($m->raw, 'document.filename')) ? data_get($m->raw, 'document.filename') : null,
                    'received_at' => $receivedAt->toIso8601String()];
            }
            $rows[] = [
                'id' => $id,
                'workspace_id' => $workspaceId,
                'number_id' => $numberId,
                'direction' => Direction::Inbound->value,
                'provider_message_id' => $m->messageId,
                'contact_phone' => $m->from,
                'type' => $m->type,
                'body' => array_filter([
                    'text' => $m->text,
                    'contact_name' => $m->contactName,
                    'media_id' => $m->mediaId,
                    'mime_type' => $m->mimeType,
                    'reply_id' => $m->replyId,
                    'context_message_id' => $m->contextMessageId,
                    'attachment_status' => $hasFile && $fetch ? 'downloading' : null,
                    'raw' => $m->raw,
                ], fn ($v) => $v !== null),
                'status' => MessageStatus::Received->value,
                'received_at' => $receivedAt->format(DATE_ATOM),
                'created_at' => $writtenAt->format(DATE_ATOM),
                'updated_at' => $now->format(DATE_ATOM),
            ];
            $events[] = new MessageReceived($workspaceId, $numberId, $id, $m);
            $logged[] = new LoggedMessage(
                messageId: $id,
                numberId: $numberId,
                direction: Direction::Inbound,
                contactPhone: $m->from,
                type: $m->type,
                at: $receivedAt,
                preview: $m->text,
                contactName: $m->contactName,
                fromAd: isset($m->raw['referral']),
                replyId: $m->replyId,
            );
        }

        if ($rows !== []) {
            $columns = 'id, workspace_id, number_id, direction, provider_message_id, contact_phone, type, body, status, received_at, created_at, updated_at';
            Kept::affect("insert into whatsapp_messages ({$columns}) select {$columns} from jsonb_to_recordset(?::jsonb) as m (id uuid, workspace_id uuid, number_id uuid, direction text,"
                .' provider_message_id text, contact_phone text, type text, body jsonb, status text, received_at timestamptz, created_at timestamptz, updated_at timestamptz)', [json_encode($rows, JSON_THROW_ON_ERROR)]);
            $this->dispatcher->dispatch(new MessagesLogged($workspaceId, $logged));
        }
        foreach (array_chunk($media, FetchInboundMedia::PER_JOB) as $chunk) {
            FetchInboundMedia::dispatch($chunk)->afterCommit();
        }

        return $events;
    }

    /**
     * @param  list<array{0: string, 1: StatusUpdate}>  $items
     * @return list<object>
     */
    private function applyStatuses(array $items, string $workspaceId): array
    {
        if ($items === []) {
            return [];
        }

        $reduced = [];
        $free = [];
        foreach ($items as [$numberId, $s]) {
            // whichever message it was, also one that Trik didn't send: the window is the customer's
            if ($s->freeUntil !== null && $s->timestamp >= ($free[$s->recipient]['at'] ?? 0) && $s->timestamp < now()->getTimestamp() + 600 && preg_match('/^\d{5,20}$/', $s->recipient) === 1) {
                $free[$s->recipient] = ['until' => $s->freeUntil, 'at' => $s->timestamp];
            }
            $stage = match ($s->status) {
                MessageStatus::Sent => 'sent',
                MessageStatus::Delivered => 'delivered',
                MessageStatus::Read => 'read',
                default => 'failed',
            };
            self::reduce($reduced, $numberId, $s->messageId, [
                'row' => $s->rowId,
                $stage => Carbon::createFromTimestamp($s->timestamp > 0 ? $s->timestamp : time())->toIso8601String(),
                'errors' => $s->errors === [] ? null : ['provider_errors' => $s->errors],
                'pricing' => $s->pricingCategory === null && $s->pricingBillable === null ? null
                    : ['category' => $s->pricingCategory, 'billable' => $s->pricingBillable, 'type' => $s->pricingType, 'subtype' => $s->pricingSubtype],
            ]);
        }

        [$events, $unmatched] = $this->moveStatuses($reduced, $workspaceId);
        if ($unmatched !== []) {
            $this->keepEarly($unmatched, $workspaceId);
        }
        if ($free !== []) {
            $events[] = new FreeEntryWindowsSeen($workspaceId, $free);
        }

        return $events;
    }

    /**
     * One row per message: the earliest time seen for each stage, any errors, and Meta's pricing (sent and delivered
     * statuses carry it): the delivered one wins.
     *
     * @param  array<string, StatusRow>  $reduced
     * @param  array{sent?: string|null, delivered?: string|null, read?: string|null, failed?: string|null, errors?: array<string, mixed>|null, pricing?: Pricing|null, row?: string|null}  $more
     */
    private static function reduce(array &$reduced, string $numberId, string $messageId, array $more): void
    {
        $r = $reduced[$numberId.'|'.$messageId] ?? ['number_id' => $numberId, 'id' => $messageId, 'sent' => null, 'delivered' => null, 'read' => null, 'failed' => null, 'errors' => null, 'pricing' => null, 'row' => null];
        foreach (['sent', 'delivered', 'read', 'failed'] as $stage) {
            $at = $more[$stage] ?? null;
            if ($at !== null) {
                $r[$stage] = $r[$stage] === null ? $at : min($r[$stage], $at);
            }
        }
        $r['errors'] = $more['errors'] ?? $r['errors'];
        $r['row'] ??= $more['row'] ?? null;
        if (isset($more['pricing']) && ($r['pricing'] === null || isset($more['delivered']))) {
            $r['pricing'] = $more['pricing'];
        }
        $reduced[$numberId.'|'.$messageId] = $r;
    }

    /**
     * WhatsApp can report on a message before Trik has stored its id: the answer to the send and the status take different
     * roads, and outcomes are written in batches. Such a status matches nothing yet, so it is kept, in this transaction,
     * for ApplyEarlyStatuses.
     *
     * Most statuses without a message are not early: they are about messages of the seller's phone app, of another
     * platform on the number, or of long ago. Only a number Trik is sending from can have an early one, so for the others
     * nothing is written. The question is asked after the update, and what it asks was committed before the message left
     * and stays true for minutes after its id is stored: an id stored between the two statements doesn't slip through.
     * A status that names its message (SendTag) is surely about one of ours and is always kept: LateReceipts may need it.
     *
     * @param  array<string, StatusRow>  $unmatched
     */
    private function keepEarly(array $unmatched, string $workspaceId): void
    {
        $rows = [];
        $numbers = [];
        foreach ($unmatched as $r) {
            if (strlen($r['id']) <= 255) { // as long as an id we could have stored
                $numbers[$r['number_id']] = true;
                $rows[] = ['number_id' => $r['number_id'], 'id' => $r['id'], 'statuses' => array_filter(array_diff_key($r, ['number_id' => 0, 'id' => 0]), fn (mixed $v): bool => $v !== null)];
            }
        }

        // a single message is sent, or given up, within 2 hours (whatsapp:sweep), a campaign's within 13
        $kept = DB::affectingStatement(<<<'SQL'
            with sending as materialized (
                select n.id from unnest(?::uuid[]) n (id) where coalesce(
                    (select true from whatsapp_broadcast_stats s where s.workspace_id = ? and s.number_id = n.id and s.updated_at > now() - interval '1 day'
                        and (s.queued > 0 or s.updated_at > now() - interval '10 minutes') limit 1),
                    (select true from whatsapp_messages m where m.number_id = n.id and m.created_at > now() - interval '3 hours' and m.direction = 'out'
                        order by m.created_at desc limit 1),
                    false)
            )
            insert into whatsapp_early_statuses (id, workspace_id, number_id, provider_message_id, statuses)
            select uuidv7(), ?, e.number_id, e.id, e.statuses
            from jsonb_to_recordset(?::jsonb) as e (number_id uuid, id text, statuses jsonb)
            where e.statuses ->> 'row' is not null or exists (select 1 from sending where sending.id = e.number_id)
            SQL, ['{'.implode(',', array_keys($numbers)).'}', $workspaceId, $workspaceId, json_encode($rows, JSON_THROW_ON_ERROR)]);

        if ($kept > 0) {
            // the queue being away must not cost the batch its events: whatsapp:sweep queues the job too
            DB::afterCommit(fn () => rescue(function () use ($workspaceId): void {
                ApplyEarlyStatuses::dispatch($workspaceId)->delay(ApplyEarlyStatuses::DELAY_SECONDS);
            }));
        }
    }

    /**
     * Applies kept statuses whose message has its id by now, and deletes them. Must run inside the workspace and inside a
     * transaction, like process().
     *
     * @param  string|null  $after  go on behind this one (`last` of the batch before)
     * @param  bool  $all  false: only those kept in the last minute
     * @return array{events: list<object>, taken: int, last: string|null}
     */
    public function processEarly(string $workspaceId, int $limit, ?string $after = null, bool $all = true): array
    {
        // an array, not a join: the table is analyzed while it is empty, and a plan made for one row compares every kept
        // status with every one of the batch (100,000 kept: 10 seconds)
        $rows = DB::select(sprintf(<<<'SQL'
            delete from whatsapp_early_statuses where workspace_id = ? and id = any(array(
                select e.id from whatsapp_early_statuses e cross join lateral (
                    (select 1 from whatsapp_broadcast_sends s where s.number_id = e.number_id and s.provider_message_id = e.provider_message_id
                        and s.provider_message_id is not null and s.created_at >= now() - interval '%1$d days' limit 1)
                    union all
                    (select 1 from whatsapp_messages m where m.number_id = e.number_id and m.provider_message_id = e.provider_message_id
                        and m.provider_message_id is not null and m.created_at >= now() - interval '%1$d days' limit 1)
                    limit 1
                ) stored
                where e.workspace_id = ? and e.id > ? and (? or e.created_at > now() - interval '70 seconds')
                order by e.id limit ? for update of e skip locked
            ))
            returning id, number_id, provider_message_id, statuses
            SQL, self::STATUS_WINDOW_DAYS), [$workspaceId, $workspaceId, $after ?? '00000000-0000-0000-0000-000000000000', $all, $limit]);

        $reduced = [];
        foreach ($rows as $row) {
            self::reduce($reduced, $row->number_id, $row->provider_message_id, json_decode($row->statuses, true, flags: JSON_THROW_ON_ERROR));
            $after = max($after ?? '', (string) $row->id);
        }

        return ['events' => $this->moveStatuses($reduced, $workspaceId)[0], 'taken' => count($rows), 'last' => $after];
    }

    /**
     * @param  array<string, StatusRow>  $reduced
     * @return array{0: list<object>, 1: array<string, StatusRow>} the events to publish, and the statuses without a message
     */
    private function moveStatuses(array $reduced, string $workspaceId): array
    {
        if ($reduced === []) {
            return [[], []];
        }

        $unmatched = $reduced;
        $bindings = array_map(fn (string $column): string => Kept::array(array_column($reduced, $column)), ['number_id', 'id', 'sent', 'delivered', 'read', 'failed']);
        $bindings[] = Kept::array(array_map(fn (array $r): ?string => $r['errors'] === null ? null : json_encode($r['errors'], JSON_THROW_ON_ERROR), $reduced));

        $events = [];
        $delivered = [];

        foreach ($this->update($workspaceId, 'whatsapp_messages', $bindings, $unmatched, "and t.direction = 'out'", 't.id', ', t.contact_phone, t.type, t.automatic, t.sent_by') as $row) {
            $events[] = new MessageStatusChanged($row['workspace_id'], $row['number_id'], $row['id'], $row['provider_message_id'], MessageStatus::from($row['new_status']));
            if (self::deliveredNow($row)) {
                $source = $row['automatic'] === '1' ? 'automatic' : ($row['sent_by'] !== '' ? 'agent' : 'api');
                $delivered[] = $this->delivered($reduced[$row['number_id'].'|'.$row['provider_message_id']] ?? null, $row, $source, $row['type'] === 'template', null);
            }
        }

        $progress = [];
        $counters = new BroadcastCounters;
        foreach ($this->update($workspaceId, 'whatsapp_broadcast_sends', $bindings, $unmatched, '', 't.broadcast_id as id', ', t.contact_phone') as $row) {
            $progress[$row['id']][$row['new_status']] = ($progress[$row['id']][$row['new_status']] ?? 0) + 1;
            $counters->move($row['id'], $row['old_status'], $row['new_status']);
            if (self::deliveredNow($row)) {
                $delivered[] = $this->delivered($reduced[$row['number_id'].'|'.$row['provider_message_id']] ?? null, $row, 'campaign', true, $row['id']);
            }
        }
        $counters->flush(); // the counters per broadcast (#354): one statement per batch

        if ($delivered !== []) {
            // the cost meter (MessageCosts): inside the transaction, one statement for the batch
            $this->dispatcher->dispatch(new MessagesDelivered($workspaceId, $delivered));
        }

        foreach ($progress as $broadcastId => $changes) {
            $events[] = new BroadcastProgressed($workspaceId, (string) $broadcastId, $changes);
        }

        return [$events, $unmatched];
    }

    /**
     * Delivered for the first time (Meta bills on delivery): from queued, sent or failed to delivered or read.
     *
     * @param  array<string, string>  $row
     */
    private static function deliveredNow(array $row): bool
    {
        $reached = ['delivered', 'read'];

        return in_array($row['new_status'], $reached, true) && ! in_array($row['old_status'], $reached, true);
    }

    /**
     * @param  StatusRow|null  $reduced
     * @param  array<string, string>  $row
     * @param  'campaign'|'automatic'|'agent'|'api'  $source
     */
    private function delivered(?array $reduced, array $row, string $source, bool $template, ?string $broadcastId): DeliveredMessage
    {
        $at = $reduced['delivered'] ?? $reduced['read'] ?? null;
        $pricing = $reduced['pricing'] ?? null;

        return new DeliveredMessage(
            numberId: $row['number_id'],
            contactPhone: $row['contact_phone'],
            at: $at !== null ? Carbon::parse($at) : now(),
            source: $source,
            template: $template,
            broadcastId: $broadcastId,
            pricingCategory: $pricing['category'] ?? null,
            pricingBillable: $pricing['billable'] ?? null,
            pricingType: $pricing['type'] ?? null,
            pricingSubtype: $pricing['subtype'] ?? null,
        );
    }

    /**
     * Moves statuses forward in one statement. Mirrors MessageStatus::canMoveTo():
     * failed and received are final, read beats failed, nothing moves backwards.
     * Returns only rows whose status actually changed (RETURNING old/new, PostgreSQL 18+).
     *
     * The rows are locked first, in the order of their ids: an UPDATE alone locks them as its plan meets them, which is
     * the order of the batch, and two workers with the same messages in another order waited for each other (a deadlock).
     * Then each is found again by its key, not by its place (ctid): a row that another worker changed while this one
     * waited has moved.
     *
     * PostgreSQL keeps the plan, one for each workspace (Kept). So the arrays go through a `select`: a plan for just these would always look cheaper. And the window is
     * written with now(): with its ends as bindings PostgreSQL guesses that hardly anything is in it, and reads the whole month of the workspace instead
     * of looking up each id (25 times slower with 12,000 sends). Months outside the window are left out when it runs.
     *
     * @param  list<string>  $bindings  an array for each column of `v`
     * @param  array<string, StatusRow>  $unmatched  loses those this table has a message for, moved or not
     * @param  string  $extraColumns  more columns to return (`, t.a, t.b`), as strings
     * @return list<array<string, string>> id, workspace_id, number_id, provider_message_id, old_status, new_status and the extra columns
     */
    private function update(string $workspaceId, string $table, array $bindings, array &$unmatched, string $extraWhere, string $idColumn, string $extraColumns = ''): array
    {
        $window = sprintf("t.created_at >= now() - interval '%d days' and t.created_at < now() + interval '1 day'", self::STATUS_WINDOW_DAYS); // no message is from tomorrow
        $sql = <<<SQL
            with v as (
                select * from unnest((select ?::uuid[]), (select ?::text[]), (select ?::timestamptz[]), (select ?::timestamptz[]), (select ?::timestamptz[]), (select ?::timestamptz[]), (select ?::jsonb[]))
                    as v (number_id, provider_message_id, sent_at, delivered_at, read_at, failed_at, errors)
            ),
            locked as materialized (
                select t.id, t.created_at, v.sent_at, v.delivered_at, v.read_at, v.failed_at, v.errors
                from {$table} t join v on t.number_id = v.number_id and t.provider_message_id = v.provider_message_id
                where t.provider_message_id is not null
                  and {$window}
                  {$extraWhere}
                order by t.id
                for no key update of t
            )
            update {$table} t set
                status = case
                    when t.status in ('failed', 'received', 'read') then t.status
                    when v.read_at is not null then 'read'
                    when v.failed_at is not null then 'failed'
                    when v.delivered_at is not null then 'delivered'
                    when v.sent_at is not null and t.status = 'queued' then 'sent'
                    else t.status
                end,
                sent_at = coalesce(t.sent_at, v.sent_at, v.delivered_at, v.read_at),
                delivered_at = coalesce(t.delivered_at, v.delivered_at, v.read_at),
                read_at = coalesce(t.read_at, v.read_at),
                failed_at = case when t.status in ('read', 'failed') or v.read_at is not null then t.failed_at else coalesce(t.failed_at, v.failed_at) end,
                error = coalesce(v.errors, t.error),
                updated_at = now()
            from locked v
            where t.id = v.id and t.created_at = v.created_at
              and {$window}
            returning {$idColumn}, t.workspace_id, t.number_id, t.provider_message_id, old.status as old_status, new.status as new_status{$extraColumns}
            SQL;

        $changed = [];
        foreach (Kept::selectFor($workspaceId, $sql, $bindings) as $row) {
            $r = array_map(fn (mixed $v): string => is_scalar($v) ? (string) $v : '', (array) $row);
            unset($unmatched[$r['number_id'].'|'.$r['provider_message_id']]);

            if ($r['old_status'] !== $r['new_status']) {
                $changed[] = $r;
            }
        }

        return $changed;
    }
}
