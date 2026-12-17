<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Contacts\ContactMergeStep;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use stdClass;

/** A customer merge (#273): the source's orders become the target's, and orders on a folded conversation follow it. */
final class OrdersMergeStep implements ContactMergeStep
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function merge(string $sourceId, string $targetId, ?array $conversation): array
    {
        $ws = $this->tenant->require();
        $moved = ['orders' => self::ids(DB::select('update orders_orders set contact_id = ?::uuid, updated_at = now() where workspace_id = ?::uuid and contact_id = ?::uuid returning id', [$targetId, $ws, $sourceId]))];
        if ($conversation !== null) {
            $moved['conversation'] = self::ids(DB::select('update orders_orders set conversation_id = ?::uuid where workspace_id = ?::uuid and conversation_id = ?::uuid returning id', [$conversation['into'], $ws, $conversation['from']]));
        }

        return $moved;
    }

    public function undo(string $sourceId, string $targetId, ?array $conversation, array $moved): void
    {
        $ws = $this->tenant->require();
        DB::update('update orders_orders set contact_id = ?::uuid, updated_at = now() where workspace_id = ?::uuid and contact_id = ?::uuid and id = any(?::uuid[])', [$sourceId, $ws, $targetId, self::array($moved['orders'] ?? [])]);
        if ($conversation !== null) {
            DB::update('update orders_orders set conversation_id = ?::uuid where workspace_id = ?::uuid and conversation_id = ?::uuid and id = any(?::uuid[])', [$conversation['from'], $ws, $conversation['into'], self::array($moved['conversation'] ?? [])]);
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
