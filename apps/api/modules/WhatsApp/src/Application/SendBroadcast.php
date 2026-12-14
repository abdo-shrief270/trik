<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Http\Problem;
use App\Support\Limits\AccountLimits;
use App\Support\Limits\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Jobs\SendBroadcastChunk;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * Queues one template to many contacts from one number (the Campaigns module calls this).
 * Rows are inserted in bulk and sent by chunk jobs that respect the number's send rate.
 * At scale (ADR 0010) the Go dispatcher takes over the sending; the table stays the same.
 */
final class SendBroadcast
{
    public const CHUNK = 200;

    public function __construct(private readonly AccountLimits $limits) {}

    /**
     * @param  list<PhoneNumber>  $recipients
     * @return int sends queued (duplicates in the list are dropped)
     *
     * @throws Problem 403 broadcast-daily-cap when the workspace's sends today (UTC) plus these would pass its daily
     *                 cap (#424): the whole broadcast is refused, nothing is queued
     */
    public function handle(WhatsAppNumber $number, string $broadcastId, TemplateMessage $template, array $recipients): int
    {
        $unique = [];
        foreach ($recipients as $to) {
            $unique[$to->digits] = $to;
        }

        $now = now();
        $ids = [];
        $workspaceId = (string) $number->workspace_id;
        $cap = $this->limits->value(Limit::BroadcastDailyCap, $workspaceId);

        DB::transaction(function () use ($unique, $number, $broadcastId, $template, $now, $workspaceId, $cap, &$ids): void {
            // one broadcast at a time per workspace past this point, so two can't both fit under the cap
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['broadcast-cap:'.$workspaceId]);
            $today = DB::table('whatsapp_broadcast_sends')->where('workspace_id', $workspaceId)
                ->where('created_at', '>=', $now->copy()->utc()->startOfDay())->count();
            if ($today + count($unique) > $cap) {
                throw Problem::forbidden('broadcast-daily-cap', "This workspace can send {$cap} broadcast messages a day (UTC); {$today} are queued or sent today. Send fewer, or try again tomorrow.");
            }

            foreach (array_chunk(array_values($unique), 1000) as $chunk) {
                $rows = [];

                foreach ($chunk as $to) {
                    $ids[] = $id = (string) Str::uuid7();
                    $rows[] = [
                        'id' => $id,
                        'workspace_id' => $number->workspace_id,
                        'number_id' => $number->id,
                        'broadcast_id' => $broadcastId,
                        'contact_phone' => $to->digits,
                        'template' => $template->name,
                        'status' => MessageStatus::Queued->value,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::table('whatsapp_broadcast_sends')->insert($rows);
            }
        });

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            SendBroadcastChunk::dispatch($number->id, $template, $chunk)->afterCommit();
        }

        return count($ids);
    }
}
