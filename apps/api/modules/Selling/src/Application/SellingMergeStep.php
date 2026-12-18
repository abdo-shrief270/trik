<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Contacts\ContactMergeStep;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * A customer merge (#273): carts, back-in-stock alerts and coupon uses follow the customer. When both customers had a
 * conversation, the source's carts move to the target's conversation before it is deleted (a cart is deleted with its
 * conversation: a checked-out cart is what gives the stock back when its order is cancelled). A conversation keeps one
 * open cart: when both had one, the source's is closed (`abandoned`) and reopened by the undo. A waiting alert the
 * target already has for the same product is cancelled on the source's side (`merged`), and waits again after the undo.
 */
final class SellingMergeStep implements ContactMergeStep
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function merge(string $sourceId, string $targetId, ?array $conversation): array
    {
        $ws = $this->tenant->require();
        $moved = ['abandoned' => [], 'conversation' => [], 'carts' => [], 'alerts_cancelled' => [], 'alerts' => [], 'redemptions' => []];

        if ($conversation !== null) {
            $moved['abandoned'] = self::ids(DB::select(
                "update selling_carts set status = 'abandoned', updated_at = now() where workspace_id = ?::uuid and conversation_id = ?::uuid and status = 'open'"
                ." and exists (select 1 from selling_carts t where t.conversation_id = ?::uuid and t.status = 'open') returning id",
                [$ws, $conversation['from'], $conversation['into']],
            ));
            $moved['conversation'] = self::ids(DB::select('update selling_carts set conversation_id = ?::uuid where workspace_id = ?::uuid and conversation_id = ?::uuid returning id', [$conversation['into'], $ws, $conversation['from']]));
        }
        $moved['carts'] = self::ids(DB::select('update selling_carts set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid returning id', [$targetId, $ws, $sourceId]));

        $moved['alerts_cancelled'] = self::ids(DB::select(
            "update selling_stock_alerts a set status = 'cancelled', outcome = 'merged', updated_at = now() where a.workspace_id = ?::uuid and a.contact_id = ?::uuid and a.status = 'waiting'"
            ." and exists (select 1 from selling_stock_alerts t where t.contact_id = ?::uuid and t.status = 'waiting' and t.product_id = a.product_id and coalesce(t.variant_id, '') = coalesce(a.variant_id, '')) returning a.id",
            [$ws, $sourceId, $targetId],
        ));
        $moved['alerts'] = self::ids(DB::select('update selling_stock_alerts set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid returning id', [$targetId, $ws, $sourceId]));
        $moved['redemptions'] = self::ids(DB::select('update selling_discount_redemptions set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid returning id', [$targetId, $ws, $sourceId]));

        return $moved;
    }

    public function undo(string $sourceId, string $targetId, ?array $conversation, array $moved): void
    {
        $ws = $this->tenant->require();
        DB::update('update selling_discount_redemptions set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid and id = any(?::uuid[])', [$sourceId, $ws, $targetId, self::array($moved['redemptions'] ?? [])]);
        DB::update('update selling_stock_alerts set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid and id = any(?::uuid[])', [$sourceId, $ws, $targetId, self::array($moved['alerts'] ?? [])]);
        DB::update("update selling_stock_alerts set status = 'waiting', outcome = null, updated_at = now() where workspace_id = ?::uuid and status = 'cancelled' and outcome = 'merged' and id = any(?::uuid[])", [$ws, self::array($moved['alerts_cancelled'] ?? [])]);
        DB::update('update selling_carts set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid and id = any(?::uuid[])', [$sourceId, $ws, $targetId, self::array($moved['carts'] ?? [])]);
        if ($conversation !== null) {
            DB::update('update selling_carts set conversation_id = ?::uuid where workspace_id = ?::uuid and conversation_id = ?::uuid and id = any(?::uuid[])', [$conversation['from'], $ws, $conversation['into'], self::array($moved['conversation'] ?? [])]);
            DB::update(
                "update selling_carts c set status = 'open', updated_at = now() where c.workspace_id = ?::uuid and c.status = 'abandoned' and c.id = any(?::uuid[])"
                ." and not exists (select 1 from selling_carts o where o.conversation_id = c.conversation_id and o.status = 'open')",
                [$ws, self::array($moved['abandoned'] ?? [])],
            );
        }
    }

    /**
     * @param  array<int, stdClass>  $rows
     * @return list<string>
     */
    private static function ids(array $rows): array
    {
        return array_values(array_map(fn (stdClass $r): string => (string) $r->id, $rows));
    }

    private static function array(mixed $ids): string
    {
        return '{'.implode(',', array_filter(is_array($ids) ? $ids : [], fn (mixed $id): bool => is_string($id) && preg_match('/^[0-9a-f-]{36}$/', $id) === 1)).'}';
    }
}
