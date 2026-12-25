<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Features\Features;
use App\Support\Queue\Turn;
use App\Support\Queue\Turns;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Events\BroadcastProgressed;
use Modules\WhatsApp\Application\Events\DeliveredMessage;
use Modules\WhatsApp\Application\Events\LoggedMessage;
use Modules\WhatsApp\Application\Events\MessageReceived;
use Modules\WhatsApp\Application\Events\MessagesDelivered;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;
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
 *    the first time go to MessagesDelivered (the cost meter: one more statement, only when some were)
 * Must run inside the workspace and inside a transaction. Returns the events to publish
 * after commit; MessagesLogged is dispatched inside the transaction (see that event).
 *
 * A message is stored at the time WhatsApp says it was written (`created_at`, whole seconds like every message), and its
 * id follows the arrival: threads, their cursors, searches and exports sort by the two, so one that WhatsApp delivers
 * late goes where it belongs and two of the same second keep the order they arrived in.
 */
final class WebhookBatchProcessor
{
    /** Status webhooks for messages older than this are ignored (keeps partition pruning). */
    public const STATUS_WINDOW_DAYS = 30;

    /** A time further back (or ahead by minutes) is not believed: the message is stored as arriving now. WhatsApp retries for 7 days. */
    private const int OLDEST_DAYS = 30;

    /** @var list<Turn> places kept for the batch's reactions (settle()) */
    private array $reserved = [];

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
        $bindings = [];

        foreach ($items as [$numberId, $m]) {
            $keys[] = '(?::uuid, ?, ?::uuid, ?::timestamptz)';
            array_push($bindings, $numberId, $m->messageId, $workspaceId, $now);
        }

        // Only ids seen for the first time come back: redeliveries stop here.
        $fresh = DB::select(
            'insert into whatsapp_inbound_keys (number_id, provider_message_id, workspace_id, created_at) values '
            .implode(', ', $keys).' on conflict do nothing returning number_id, provider_message_id',
            $bindings,
        );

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
                'body' => json_encode(array_filter([
                    'text' => $m->text,
                    'contact_name' => $m->contactName,
                    'media_id' => $m->mediaId,
                    'mime_type' => $m->mimeType,
                    'reply_id' => $m->replyId,
                    'context_message_id' => $m->contextMessageId,
                    'attachment_status' => $hasFile && $fetch ? 'downloading' : null,
                    'raw' => $m->raw,
                ], fn ($v) => $v !== null), JSON_THROW_ON_ERROR),
                'status' => MessageStatus::Received->value,
                'received_at' => $receivedAt,
                'created_at' => $writtenAt,
                'updated_at' => $now,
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
            $this->keepOrder($logged);
            DB::table('whatsapp_messages')->insert($rows);
            $this->dispatcher->dispatch(new MessagesLogged($workspaceId, $logged));
        }
        foreach (array_chunk($media, FetchInboundMedia::PER_JOB) as $chunk) {
            FetchInboundMedia::dispatch($chunk)->afterCommit();
        }

        return $events;
    }

    /**
     * What a batch sets off is queued module by module, not message by message. For a customer with several messages in
     * it, a place is kept in their line first: another worker can't start on the second message's reaction before the
     * first one's is in the queue. settle() gives the places up.
     *
     * @param  list<LoggedMessage>  $logged
     */
    private function keepOrder(array $logged): void
    {
        $first = [];
        $several = [];
        foreach ($logged as $m) {
            isset($first[$m->contactPhone]) ? $several[$m->contactPhone] = true : $first[$m->contactPhone] = $m->messageId;
        }
        foreach (array_keys($several) as $phone) {
            $turn = Turn::customer((string) $phone, $first[$phone]);
            if ($turn !== null && app(Turns::class)->reserve($turn)) {
                $this->reserved[] = $turn;
            }
        }
    }

    /** After the batch's events are published (or it failed): its reactions may run, in the order of the messages. */
    public function settle(): void
    {
        $turns = $this->reserved;
        $this->reserved = [];
        foreach ($turns as $turn) {
            app(Turns::class)->release($turn);
        }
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

        // One row per message: the earliest time seen for each stage, and any errors.
        $reduced = [];
        foreach ($items as [$numberId, $s]) {
            $key = $numberId.'|'.$s->messageId;
            $reduced[$key] ??= ['number_id' => $numberId, 'id' => $s->messageId, 'sent' => null, 'delivered' => null, 'read' => null, 'failed' => null, 'errors' => null, 'pricing' => null];
            $stage = match ($s->status) {
                MessageStatus::Sent => 'sent',
                MessageStatus::Delivered => 'delivered',
                MessageStatus::Read => 'read',
                default => 'failed',
            };
            $at = Carbon::createFromTimestamp($s->timestamp > 0 ? $s->timestamp : time())->toIso8601String();
            $reduced[$key][$stage] = $reduced[$key][$stage] === null ? $at : min($reduced[$key][$stage], $at);

            if ($s->errors !== []) {
                $reduced[$key]['errors'] = json_encode(['provider_errors' => $s->errors], JSON_THROW_ON_ERROR);
            }
            // Meta's pricing (sent and delivered statuses carry it): the delivered one wins
            if ($s->pricingCategory !== null || $s->pricingBillable !== null) {
                if ($reduced[$key]['pricing'] === null || $s->status === MessageStatus::Delivered) {
                    $reduced[$key]['pricing'] = $s;
                }
            }
        }

        $values = [];
        $bindings = [];
        foreach ($reduced as $r) {
            $values[] = '(?::uuid, ?, ?::timestamptz, ?::timestamptz, ?::timestamptz, ?::timestamptz, ?::jsonb)';
            array_push($bindings, $r['number_id'], $r['id'], $r['sent'], $r['delivered'], $r['read'], $r['failed'], $r['errors']);
        }

        $events = [];
        $delivered = [];

        foreach ($this->update('whatsapp_messages', $values, $bindings, "and t.direction = 'out'", 't.id', ', t.contact_phone, t.type, t.automatic, t.sent_by') as $row) {
            $events[] = new MessageStatusChanged($row['workspace_id'], $row['number_id'], $row['id'], $row['provider_message_id'], MessageStatus::from($row['new_status']));
            if (self::deliveredNow($row)) {
                $source = $row['automatic'] === '1' ? 'automatic' : ($row['sent_by'] !== '' ? 'agent' : 'api');
                $delivered[] = $this->delivered($reduced[$row['number_id'].'|'.$row['provider_message_id']] ?? null, $row, $source, $row['type'] === 'template', null);
            }
        }

        $progress = [];
        $counters = new BroadcastCounters;
        foreach ($this->update('whatsapp_broadcast_sends', $values, $bindings, '', 't.broadcast_id as id', ', t.contact_phone') as $row) {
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

        return $events;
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
     * @param  array<string, mixed>|null  $reduced
     * @param  array<string, string>  $row
     * @param  'campaign'|'automatic'|'agent'|'api'  $source
     */
    private function delivered(?array $reduced, array $row, string $source, bool $template, ?string $broadcastId): DeliveredMessage
    {
        $at = $reduced['delivered'] ?? $reduced['read'] ?? null;
        $pricing = $reduced['pricing'] ?? null;
        $pricing = $pricing instanceof StatusUpdate ? $pricing : null;

        return new DeliveredMessage(
            numberId: $row['number_id'],
            contactPhone: $row['contact_phone'],
            at: is_string($at) ? Carbon::parse($at) : now(),
            source: $source,
            template: $template,
            broadcastId: $broadcastId,
            pricingCategory: $pricing?->pricingCategory,
            pricingBillable: $pricing?->pricingBillable,
            pricingType: $pricing?->pricingType,
            pricingSubtype: $pricing?->pricingSubtype,
        );
    }

    /**
     * Moves statuses forward in one statement. Mirrors MessageStatus::canMoveTo():
     * failed and received are final, read beats failed, nothing moves backwards.
     * Returns only rows whose status actually changed (RETURNING old/new, PostgreSQL 18+).
     *
     * @param  list<string>  $values
     * @param  list<mixed>  $bindings
     * @param  string  $extraColumns  more columns to return (`, t.a, t.b`), as strings
     * @return list<array<string, string>> id, workspace_id, number_id, provider_message_id, old_status, new_status and the extra columns
     */
    private function update(string $table, array $values, array $bindings, string $extraWhere, string $idColumn, string $extraColumns = ''): array
    {
        $sql = <<<SQL
            with v (number_id, provider_message_id, sent_at, delivered_at, read_at, failed_at, errors) as (values %s)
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
            from v
            where t.number_id = v.number_id
              and t.provider_message_id = v.provider_message_id
              and t.provider_message_id is not null
              and t.created_at >= now() - interval '%d days'
              {$extraWhere}
            returning {$idColumn}, t.workspace_id, t.number_id, t.provider_message_id, old.status as old_status, new.status as new_status{$extraColumns}
            SQL;

        $changed = [];

        foreach (DB::select(sprintf($sql, implode(', ', $values), self::STATUS_WINDOW_DAYS), $bindings) as $row) {
            $r = array_map(fn (mixed $v): string => is_scalar($v) ? (string) $v : '', (array) $row);

            if ($r['old_status'] !== $r['new_status']) {
                $changed[] = $r;
            }
        }

        return $changed;
    }
}
