<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Limits\AccountLimits;
use App\Support\Limits\Limit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Counters per broadcast (#354) and the workspace's use of its daily broadcast cap (#424), for other modules. */
final class BroadcastStats
{
    public function __construct(private readonly TenantContext $tenant, private readonly AccountLimits $limits) {}

    public function of(string $broadcastId): ?BroadcastCounts
    {
        return $this->many([$broadcastId])[$broadcastId] ?? null;
    }

    /**
     * One query, in the active workspace (row-level security).
     *
     * @param  list<string>  $broadcastIds
     * @return array<string, BroadcastCounts>
     */
    public function many(array $broadcastIds): array
    {
        if ($broadcastIds === []) {
            return [];
        }

        $counts = [];
        foreach (DB::table('whatsapp_broadcast_stats')->whereIn('broadcast_id', array_values(array_unique($broadcastIds)))->get() as $row) {
            $id = (string) $row->broadcast_id;
            $counts[$id] = new BroadcastCounts(
                $id,
                (int) $row->queued, (int) $row->sent, (int) $row->delivered, (int) $row->read, (int) $row->failed, (int) $row->cancelled,
                CarbonImmutable::parse((string) $row->updated_at),
            );
        }

        return $counts;
    }

    /**
     * The daily broadcast cap (#424): sends queued since midnight UTC against the workspace's cap.
     *
     * @return array{cap: int, used: int, remaining: int}
     */
    public function dailyUsage(): array
    {
        $workspace = $this->tenant->require();
        $cap = $this->limits->value(Limit::BroadcastDailyCap, $workspace);
        $used = DB::table('whatsapp_broadcast_sends')->where('workspace_id', $workspace)
            ->where('created_at', '>=', now()->utc()->startOfDay())->count();

        return ['cap' => $cap, 'used' => $used, 'remaining' => max(0, $cap - $used)];
    }
}
