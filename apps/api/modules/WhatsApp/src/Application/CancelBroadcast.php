<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Support\Facades\DB;

/**
 * Stops a broadcast: every send still queued becomes `cancelled`, in one statement. A drain job begins only what is still
 * queued, a tenth of a second's worth at a time, so after this commits only that goes out, and what was on its way ends:
 * its outcome is written over `cancelled` (BroadcastSends).
 */
final class CancelBroadcast
{
    /** @return int sends cancelled */
    public function handle(string $broadcastId): int
    {
        return BroadcastCounters::moving($broadcastId, 'queued', 'cancelled', fn (): int => DB::update(
            "update whatsapp_broadcast_sends set status = 'cancelled', lease_until = null, updated_at = now() where broadcast_id = ? and status = 'queued'",
            [$broadcastId],
        ));
    }
}
