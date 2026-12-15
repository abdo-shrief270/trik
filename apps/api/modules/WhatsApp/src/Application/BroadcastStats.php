<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Counters per broadcast (#354) and the workspace's use of its daily broadcast limit, for other modules. */
final class BroadcastStats
{
    public function __construct(private readonly TenantContext $tenant, private readonly DailyBroadcastLimit $limits) {}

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
     * The daily broadcast limit (DailyBroadcastLimit): sends queued since the workspace's midnight against its limit,
     * where the limit comes from (`override`, `plan`, `default`, `meta_tier`) and when the day ends.
     *
     * @return array{cap: int, used: int, remaining: int, source: 'override'|'plan'|'default'|'meta_tier', plan: string|null, timezone: string, resets_at: string}
     */
    public function dailyUsage(?string $numberId = null): array
    {
        return $this->limits->usage($this->tenant->require(), $numberId);
    }
}
