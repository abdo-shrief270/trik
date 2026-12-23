<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What happened to a customer's orders, between the messages of their conversation (W1): from the orders' timeline,
 * only the kinds a person answering the customer needs, and of each only the fields named here (never an address, a
 * free-text reason or a provider's id).
 */
final class ConversationOrderEvents
{
    public const int LIMIT = 200;

    /** Timeline entry => the fields of its data that are shown. */
    private const array SHOWN = [
        'created' => ['source'],
        'status_changed' => ['from', 'to', 'channel'],
        'items_changed' => ['before', 'after'],
        'risk_action' => ['action', 'score', 'threshold'],
        'order_held' => ['reason'],
        'hold_released' => [],
        'needs_call' => ['reason'],
        'address_fixed' => ['channel'],
        'address_captured' => ['channel'],
        'deposit_requested' => ['amount', 'channel'],
        'deposit_paid' => ['amount', 'cod_amount'],
        'deposit_waived' => [],
        'deposit_expired' => [],
        'payment_link_sent' => ['link_id', 'purpose'],
        'payment_link_cancelled' => ['link_id'],
        'payment_link_expired' => ['link_id'],
        'paid_online' => ['amount', 'discount', 'cod_amount', 'link_id'],
        'payment_refunded' => ['amount', 'link_id'],
        'shipment_created' => ['courier', 'tracking_number'],
        'delivery_status' => ['status'],
        'return_requested' => ['kind', 'reason'],
    ];

    /** Status moves worth a line in the chat; the others have an entry of their own (a message sent, a deposit asked). */
    private const array STATUSES = ['confirmed', 'cancelled', 'shipped', 'delivered', 'returned'];

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * The customer's order events of a page of messages, newest first: after `$from` and not after `$to` (null: open).
     *
     * @return list<array{id: string, type: string, order_id: string, order_number: string, actor_id: string|null, data: array<string, mixed>|object, at: string}>
     */
    public function forContact(string $contactId, ?string $from, ?string $to): array
    {
        $workspace = $this->tenant->require();
        $types = array_keys(self::SHOWN);
        $bindings = [$workspace, $contactId, $workspace, ...$types, ...self::STATUSES];
        $range = '';
        foreach ([[$from, '>'], [$to, '<=']] as [$at, $operator]) {
            if ($at !== null) {
                $range .= " and e.created_at {$operator} ?::timestamptz";
                $bindings[] = $at;
            }
        }
        $marks = fn (array $list): string => implode(', ', array_fill(0, count($list), '?'));

        $rows = DB::select(
            'select e.id, e.type, e.actor_id, e.data, e.created_at, o.id as order_id, o.number from orders_orders o'
            .' join orders_events e on e.order_id = o.id'
            .' where o.workspace_id = ?::uuid and o.contact_id = ?::uuid and e.workspace_id = ?::uuid and e.type in ('.$marks($types).')'
            ." and (e.type <> 'status_changed' or e.data->>'to' in (".$marks(self::STATUSES).'))'.$range
            .' order by e.created_at desc, e.id desc limit '.self::LIMIT,
            $bindings,
        );

        return array_values(array_map(function (object $row): array {
            $r = get_object_vars($row);
            $data = is_string($r['data']) ? json_decode($r['data'], true) : null;

            return [
                'id' => (string) $r['id'],
                'type' => (string) $r['type'],
                'order_id' => (string) $r['order_id'],
                'order_number' => (string) $r['number'],
                'actor_id' => $r['actor_id'] === null ? null : (string) $r['actor_id'],
                'data' => (object) array_intersect_key(is_array($data) ? $data : [], array_flip(self::SHOWN[(string) $r['type']] ?? [])),
                'at' => CarbonImmutable::parse((string) $r['created_at'])->utc()->toIso8601String(),
            ];
        }, $rows));
    }
}
