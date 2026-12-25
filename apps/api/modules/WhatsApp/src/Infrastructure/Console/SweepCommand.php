<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Application\Jobs\ApplyEarlyStatuses;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;

/**
 * Every minute (owner connection, across workspaces):
 *  - wakes the drain job for workspaces with deliveries waiting over a minute (a lost queue
 *    push, Redis restart or crash never strands a stored webhook);
 *  - the same for statuses that came before their message's id was stored, and forgets those a day old
 *    (ApplyEarlyStatuses normally deletes them after minutes);
 *  - marks outbound messages still queued after 2 hours (broadcast sends after 13 hours) as
 *    failed (`dispatch-lost`), so the seller sees them and can resend; never re-sends
 *    automatically (no duplicates).
 */
final class SweepCommand extends Command
{
    protected $signature = 'whatsapp:sweep';

    protected $description = 'Recover stranded webhook deliveries and surface messages that were never sent';

    public function handle(TenantContext $context, Shards $shards): int
    {
        $woken = 0;
        $lost = 0;
        foreach ($shards->shardOwners() as $connection) { // each shard's database (ADR 0015)
            $owner = DB::connection($connection);

            $workspaces = $owner->table('whatsapp_webhook_events')
                ->whereNull('processed_at')
                ->where('attempts', '<', ProcessWebhookEvents::MAX_ATTEMPTS)
                ->where('created_at', '<', now()->subMinute())
                ->where('created_at', '>', now()->subDays(7))
                ->distinct()
                ->pluck('workspace_id');
            $woken += count($workspaces);

            foreach ($workspaces as $workspaceId) {
                // A statement: PendingDispatch queues on destruction, which must happen inside the workspace.
                $context->run((string) $workspaceId, function () use ($workspaceId): void {
                    ProcessWebhookEvents::dispatch((string) $workspaceId);
                });
            }

            $owner->table('whatsapp_early_statuses')->where('created_at', '<', now()->subDay())->delete();
            foreach ($owner->table('whatsapp_early_statuses')->distinct()->pluck('workspace_id') as $workspaceId) {
                $context->run((string) $workspaceId, function () use ($workspaceId): void {
                    ApplyEarlyStatuses::dispatch((string) $workspaceId, all: true);
                });
            }

            $lost += $owner->table('whatsapp_messages')
                ->where('direction', 'out')
                ->where('status', 'queued')
                ->where('created_at', '<', now()->subHours(2))
                ->where('created_at', '>', now()->subDays(2))
                ->update([
                    'status' => 'failed',
                    'failed_at' => now(),
                    'error' => json_encode(['code' => 'dispatch-lost', 'message' => 'Not sent: the send job never ran. Resend if still needed.']),
                    'updated_at' => now(),
                ]);

            // Broadcast drains retry for up to 12 hours (DrainBroadcast::retryUntil); after that a
            // still-queued send was never going to go out. The broadcast's counters (#354) move in the same statement.
            $lost += (int) ($owner->selectOne(
                'with lost as (update whatsapp_broadcast_sends set status = ?, failed_at = ?, lease_until = null, error = ?::jsonb, updated_at = ?'
                ." where status = 'queued' and created_at < ? and created_at > ? returning broadcast_id),"
                .' n as (select broadcast_id, count(*) as c from lost group by broadcast_id),'
                .' moved as (update whatsapp_broadcast_stats s set queued = s.queued - n.c, failed = s.failed + n.c, updated_at = ? from n where s.broadcast_id = n.broadcast_id returning 1)'
                .' select coalesce(sum(c), 0) as total, (select count(*) from moved) as stats from n',
                ['failed', now(), json_encode(['code' => 'dispatch-lost', 'message' => 'Not sent within the broadcast window.']), now(), now()->subHours(13), now()->subDays(3), now()],
            )->total ?? 0);
        }

        $this->info($woken.' workspaces woken, '.$lost.' messages marked failed');

        return self::SUCCESS;
    }
}
