<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Support\Facades\DB;

/**
 * Stops a broadcast: every send still queued becomes `cancelled`, in one statement. A drain job checks each send is
 * still queued right before it goes out (the same update that counts the attempt), so nothing is sent after this
 * commits, except the at most one message per drain job already handed to the provider.
 */
final class CancelBroadcast
{
    /** @return int sends cancelled */
    public function handle(string $broadcastId): int
    {
        return DB::transaction(function () use ($broadcastId): int {
            $cancelled = DB::update(
                "update whatsapp_broadcast_sends set status = 'cancelled', lease_until = null, updated_at = now() where broadcast_id = ? and status = 'queued'",
                [$broadcastId],
            );

            $counters = new BroadcastCounters;
            $counters->move($broadcastId, 'queued', 'cancelled', $cancelled);
            $counters->flush();

            return $cancelled;
        });
    }
}
