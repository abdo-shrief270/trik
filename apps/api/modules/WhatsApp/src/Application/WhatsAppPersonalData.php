<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Infrastructure\Models\Message;

/**
 * WhatsApp messages in privacy requests (#293). The export has the person's conversation messages (newest
 * `EXPORT_LIMIT`, with their content) and how many campaign messages they were sent. A store's redaction request doesn't
 * touch them: it is the seller's own WhatsApp conversation with the person. A direct erasure (`erase`) deletes their
 * messages and campaign sends; the daily message costs stay (counts and amounts per day, no one named), and so do the
 * provider's raw deliveries until they age out (`whatsapp.retention.webhook_events_months`).
 */
final class WhatsAppPersonalData implements PersonalDataSource
{
    public const int EXPORT_LIMIT = 5000;

    public function name(): string
    {
        return 'messages';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        return $subject;
    }

    public function export(DataSubject $subject): array
    {
        if ($subject->phones === []) {
            return [];
        }

        $messages = Message::query()->whereIn('contact_phone', $subject->phones)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::EXPORT_LIMIT)
            ->get(['contact_phone', 'direction', 'type', 'body', 'status', 'sent_at', 'delivered_at', 'read_at', 'received_at', 'created_at']);

        return [
            'conversation_messages' => array_values($messages->reverse()->map(fn (Message $m): array => [
                'phone' => $m->contact_phone,
                'direction' => $m->direction->value,
                'type' => $m->type,
                'content' => $m->body,
                'status' => $m->status->value,
                'at' => $m->created_at?->toIso8601String(),
            ])->all()),
            'campaign_messages' => (int) DB::table('whatsapp_broadcast_sends')->whereIn('contact_phone', $subject->phones)->count(),
            'truncated' => $messages->count() >= self::EXPORT_LIMIT,
        ];
    }

    public function redact(DataSubject $subject): int
    {
        if (! $subject->erase || $subject->phones === []) {
            return 0;
        }

        // the (workspace_id, contact_phone, created_at) indexes on both tables: one person's history, every partition
        return DB::table('whatsapp_messages')->whereIn('contact_phone', $subject->phones)->delete()
            + BroadcastCounters::together(function (BroadcastCounters $counters) use ($subject): int {
                $gone = DB::select('delete from whatsapp_broadcast_sends where contact_phone in ('.implode(', ', array_fill(0, count($subject->phones), '?')).') returning broadcast_id, status', $subject->phones);
                foreach ($gone as $send) {
                    if ($send->status === 'queued') {
                        $counters->move((string) $send->broadcast_id, 'queued', 'cancelled'); // it never goes out: its campaign must not wait for it
                    }
                }

                return count($gone);
            });
    }
}
