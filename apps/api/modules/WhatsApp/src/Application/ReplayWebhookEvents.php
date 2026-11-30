<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;

/**
 * Gives the current workspace's parked webhook deliveries (gave up after MAX_ATTEMPTS, kept with their error) another
 * full set of attempts, and wakes the drain (#425: Trik support, after fixing the cause). Processed deliveries are never
 * replayed: processing isn't meant to run twice. Call inside the workspace. Returns how many.
 */
final class ReplayWebhookEvents
{
    public function handle(string $workspaceId): int
    {
        $count = DB::table('whatsapp_webhook_events')->where('workspace_id', $workspaceId)->whereNull('processed_at')
            ->where('attempts', '>=', ProcessWebhookEvents::MAX_ATTEMPTS)->update(['attempts' => 0, 'last_error' => null]);
        if ($count > 0) {
            ProcessWebhookEvents::dispatch($workspaceId);
        }

        return $count;
    }
}
