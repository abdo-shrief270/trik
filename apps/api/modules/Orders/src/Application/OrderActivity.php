<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A customer's order milestones for the contact timeline (#77): created, then confirmed, shipped, delivered, returned or
 * cancelled, from the orders' own timelines. One query per page, newest first, keyset on (created_at, id). Both tables
 * are filtered by the active workspace too (defence in depth over row-level security, and the leading column of
 * orders_orders_contact_idx).
 */
final class OrderActivity
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** status_changed `to` => timeline type */
    private const array MILESTONES = [
        'confirmed' => 'order_confirmed',
        'shipped' => 'order_shipped',
        'delivered' => 'order_delivered',
        'returned' => 'order_returned',
        'cancelled' => 'order_cancelled',
    ];

    /**
     * @param  array{0: CarbonImmutable, 1: string}|null  $before  (at, id) of the last event already shown
     * @return list<array{id: string, type: string, at: CarbonImmutable, actor_id: string|null, data: array<string, mixed>}>
     */
    public function forContact(string $contactId, ?array $before, int $limit): array
    {
        $rows = DB::select(
            "select e.id, e.type, e.data->>'to' as to_status, e.actor_id, e.created_at, o.id as order_id, o.number"
            .' from orders_orders o join orders_events e on e.order_id = o.id'
            ." where o.workspace_id = ?::uuid and e.workspace_id = ?::uuid and o.contact_id = ?::uuid and (e.type = 'created' or (e.type = 'status_changed' and e.data->>'to' = any(?::text[])))"
            .($before !== null ? ' and (e.created_at, e.id) < (?::timestamptz, ?::uuid)' : '')
            .' order by e.created_at desc, e.id desc limit ?',
            [$workspace = $this->tenant->require(), $workspace, $contactId, '{'.implode(',', array_keys(self::MILESTONES)).'}', ...($before !== null ? [$before[0]->format('Y-m-d H:i:s.uP'), $before[1]] : []), $limit],
        );

        return array_values(array_map(function (object $row): array {
            $r = get_object_vars($row);

            return [
                'id' => (string) $r['id'],
                'type' => $r['type'] === 'created' ? 'order_created' : self::MILESTONES[(string) $r['to_status']],
                'at' => CarbonImmutable::parse((string) $r['created_at'])->utc(),
                'actor_id' => $r['actor_id'] !== null ? (string) $r['actor_id'] : null,
                'data' => ['order_id' => (string) $r['order_id'], 'number' => (string) $r['number']], ];
        }, $rows));
    }
}
