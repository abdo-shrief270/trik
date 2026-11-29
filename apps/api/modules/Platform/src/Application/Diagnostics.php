<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "What happened?" for one workspace (#421), from the metadata-only definer functions: a timeline of milestones,
 * problems, team events and staff actions; and diagnostics per number (recent sends, recipient masked, no text), per
 * store (problem deliveries, no payload) and for confirmations (failed and escalated runs).
 */
final class Diagnostics
{
    /** @return list<array{at: string, kind: string, detail: array<string, mixed>}> */
    public function timeline(string $workspaceId): array
    {
        $rows = DB::select('select at, kind, detail from admin_workspace_timeline(?)', [$workspaceId]);

        return array_values(array_map(fn (\stdClass $r): array => [
            'at' => Carbon::parse((string) $r->at)->toIso8601String(),
            'kind' => (string) $r->kind,
            'detail' => (array) json_decode((string) $r->detail, true),
        ], $rows));
    }

    /** @return array<string, mixed> */
    public function diagnostics(string $workspaceId): array
    {
        /** @var array<string, mixed> $detail */
        $detail = json_decode((string) DB::selectOne('select admin_workspace_detail(?) as d', [$workspaceId])->d, true);
        $json = fn (string $sql, array $args): array => (array) json_decode((string) DB::selectOne($sql, $args)->j, true);

        $numbers = array_map(fn (array $n): array => [
            'id' => $n['id'],
            'display_phone_number' => $n['display_phone_number'],
            'provider' => $n['provider'],
            'status' => $n['status'],
            'last_webhook_at' => $n['last_webhook_at'],
            'sends' => $json('select admin_number_sends(?, ?, 50) as j', [$workspaceId, $n['id']]),
        ], is_array($detail['numbers'] ?? null) ? $detail['numbers'] : []);

        $stores = array_map(fn (array $s): array => [
            'id' => $s['id'],
            'platform' => $s['platform'],
            'shop_domain' => $s['shop_domain'],
            'status' => $s['status'],
            'last_webhook_at' => $s['last_webhook_at'],
            'problems' => $json('select admin_store_problems(?, ?, 50) as j', [$workspaceId, $s['id']]),
        ], is_array($detail['stores'] ?? null) ? $detail['stores'] : []);

        return [
            'numbers' => array_values($numbers),
            'stores' => array_values($stores),
            'confirmation_problems' => $json('select admin_confirmation_problems(?, 50) as j', [$workspaceId]),
            'confirmations_30d' => $detail['confirmations_30d'] ?? [],
        ];
    }
}
