<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Dispatcher\BroadcastHandover;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\Jobs\ResumeBroadcastDrain;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * Queues one template to many contacts from one number (the Campaigns module calls this).
 * Rows are inserted in bulk, then drain jobs send them, many at once and within the number's rate
 * (DrainBroadcast), or, where `go_dispatcher` is on, hand them to the Go dispatcher (ADR 0017); the table is the same.
 */
final class SendBroadcast
{
    /** One drain job for so many sends: one worker keeps an ordinary number's rate, and this is half a minute of it. */
    private const int PER_DRAIN = 2000;

    /** Rows per insert statement. */
    private const INSERT_CHUNK = 1000;

    public function __construct(private readonly DailyBroadcastLimit $limits) {}

    /**
     * @param  list<PhoneNumber>  $recipients
     * @return int sends queued (duplicates in the list are dropped)
     *
     * @throws Problem see stream()
     */
    public function handle(WhatsAppNumber|string $number, string $broadcastId, TemplateMessage $template, array $recipients): int
    {
        $unique = [];
        foreach ($recipients as $to) {
            $unique[$to->digits] = $to->digits;
        }

        return $this->stream($number, $broadcastId, $template, [array_values($unique)], count($unique));
    }

    /**
     * Queues a broadcast whose recipients come in chunks (an audience streamed from the database): memory stays flat
     * whatever the size. Everything is inserted in one transaction, so a refused or interrupted broadcast leaves
     * nothing queued; inside a caller's transaction, the drain jobs are queued only once it commits.
     *
     * @param  WhatsAppNumber|string  $number  the number or its id (other modules hold only the id)
     * @param  iterable<list<string|PhoneNumber>>  $chunks  phone digits (wa_id format); a phone appears once in all
     * @param  int|null  $expected  the expected count, to refuse an over-cap broadcast before inserting anything
     * @return int sends queued
     *
     * @throws Problem 403 broadcast-daily-cap when the workspace's sends today (its time zone) plus these would pass its
     *                 daily limit (DailyBroadcastLimit): the whole broadcast is refused, nothing is queued (Campaigns asks
     *                 DailyBroadcastLimit::reserve() first and queues only what fits); 409 number-disconnected
     */
    public function stream(WhatsAppNumber|string $number, string $broadcastId, TemplateMessage $template, iterable $chunks, ?int $expected = null): int
    {
        $number = is_string($number) ? WhatsAppNumber::query()->findOrFail($number) : $number;

        if ($number->status !== 'active') {
            throw Problem::conflict('number-disconnected', 'This WhatsApp number is disconnected: connect it again to send.');
        }

        $now = now();
        $workspaceId = (string) $number->workspace_id;

        $queued = DB::transaction(function () use ($chunks, $number, $broadcastId, $template, $now, $workspaceId, $expected): int {
            // one broadcast at a time per workspace past this point, so two can't both fit under the limit
            ['cap' => $cap, 'used' => $today] = $this->limits->reserve($workspaceId, $number->id);

            if ($expected !== null && $today + $expected > $cap) {
                throw self::overCap($cap, $today);
            }

            $count = 0;
            foreach ($chunks as $chunk) {
                foreach (array_chunk($chunk, self::INSERT_CHUNK) as $part) {
                    $rows = [];
                    foreach ($part as $to) {
                        $rows[] = [
                            'id' => (string) Str::uuid7(),
                            'workspace_id' => $workspaceId,
                            'number_id' => $number->id,
                            'broadcast_id' => $broadcastId,
                            'contact_phone' => $to instanceof PhoneNumber ? $to->digits : $to,
                            'template' => $template->name,
                            'status' => MessageStatus::Queued->value,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                    DB::table('whatsapp_broadcast_sends')->insert($rows);
                    $count += count($rows);
                }

                if ($today + $count > $cap) {
                    throw self::overCap($cap, $today);
                }
            }

            if ($count > 0) {
                DB::insert(
                    'insert into whatsapp_broadcast_stats (broadcast_id, workspace_id, number_id, queued, created_at, updated_at) values (?, ?, ?, ?, ?, ?)'
                    .' on conflict (broadcast_id) do update set queued = whatsapp_broadcast_stats.queued + excluded.queued, updated_at = excluded.updated_at',
                    [$broadcastId, $workspaceId, $number->id, $count, $now, $now],
                );
            }

            return $count;
        });

        if ($queued > 0) {
            $this->drain($number, $broadcastId, $template, $queued);
            // the tier warning (#54): at most once a minute per number (a campaign queues in many parts)
            if (Cache::add('whatsapp-tier-check:'.$number->id, 1, 60)) {
                app(NumberHealth::class)->checkTier($number);
            }
        }

        return $queued;
    }

    /**
     * Wakes a broadcast whose counters stopped moving (a lost job, a worker restart; the Campaigns tick calls it): one
     * drain per slot, unique per broadcast and slot (ResumeBroadcastDrain), so waking it every minute through a long
     * outage doesn't pile up jobs. Parallel drains never take the same send (leases), so an extra one costs nothing.
     */
    public function resume(string $numberId, string $broadcastId, TemplateMessage $template): void
    {
        $number = WhatsAppNumber::query()->find($numberId);
        $plans = $number !== null && BroadcastHandover::takes($number);
        foreach (range(1, $plans ? 1 : self::drains()) as $slot) {
            ResumeBroadcastDrain::dispatch($numberId, $broadcastId, $template, $slot)->onQueue(BroadcastHandover::queue($plans, $broadcastId))->afterCommit();
        }
    }

    private function drain(WhatsAppNumber $number, string $broadcastId, TemplateMessage $template, int $sends): void
    {
        // one job is enough to plan for the Go dispatcher
        $plans = BroadcastHandover::takes($number);
        $jobs = $plans ? 1 : min(self::drains(), (int) ceil($sends / self::PER_DRAIN));
        foreach (range(1, $jobs) as $_) {
            DrainBroadcast::dispatch($number->id, $broadcastId, $template)->onQueue(BroadcastHandover::queue($plans, $broadcastId))->afterCommit();
        }
    }

    /** Drain jobs of one broadcast at most (the number's rate is shared between them). */
    private static function drains(): int
    {
        return max(1, (int) config('whatsapp.broadcast_drains', 8));
    }

    private static function overCap(int $cap, int $today): Problem
    {
        return Problem::forbidden('broadcast-daily-cap', "This workspace can send {$cap} broadcast messages a day; {$today} are queued or sent today. Send fewer, or try again tomorrow.");
    }
}
