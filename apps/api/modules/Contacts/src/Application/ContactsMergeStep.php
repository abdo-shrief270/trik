<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Contacts\ContactMergeStep;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use stdClass;

/** A customer merge (#273), this module's own rows: deals and tasks follow the customer (and a folded conversation); suggested pairs naming the source are settled. */
final class ContactsMergeStep implements ContactMergeStep
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function merge(string $sourceId, string $targetId, ?array $conversation): array
    {
        $ws = $this->tenant->require();
        $moved = [];
        foreach (['deals' => 'contacts_deals', 'tasks' => 'contacts_tasks'] as $key => $table) {
            $moved[$key] = self::ids(DB::select("update {$table} set contact_id = ?::uuid, updated_at = now() where workspace_id = ?::uuid and contact_id = ?::uuid returning id", [$targetId, $ws, $sourceId]));
            if ($conversation !== null) {
                $moved["{$key}_conversation"] = self::ids(DB::select("update {$table} set conversation_id = ?::uuid where workspace_id = ?::uuid and conversation_id = ?::uuid returning id", [$conversation['into'], $ws, $conversation['from']]));
            }
        }
        // suggested pairs that named the source are settled by this merge
        $moved['pairs'] = self::ids(DB::select(
            "update contacts_duplicates set status = 'merged', decided_at = now() where workspace_id = ?::uuid and status = 'open' and (contact_a = ?::uuid or contact_b = ?::uuid) returning id",
            [$ws, $sourceId, $sourceId],
        ));

        return $moved;
    }

    public function undo(string $sourceId, string $targetId, ?array $conversation, array $moved): void
    {
        $ws = $this->tenant->require();
        foreach (['deals' => 'contacts_deals', 'tasks' => 'contacts_tasks'] as $key => $table) {
            DB::update("update {$table} set contact_id = ?::uuid, updated_at = now() where workspace_id = ?::uuid and contact_id = ?::uuid and id = any(?::uuid[])", [$sourceId, $ws, $targetId, self::array($moved[$key] ?? [])]);
            if ($conversation !== null) {
                DB::update("update {$table} set conversation_id = ?::uuid where workspace_id = ?::uuid and conversation_id = ?::uuid and id = any(?::uuid[])", [$conversation['from'], $ws, $conversation['into'], self::array($moved["{$key}_conversation"] ?? [])]);
            }
        }
        DB::update("update contacts_duplicates set status = 'open', decided_at = null, decided_by = null where workspace_id = ?::uuid and status = 'merged' and id = any(?::uuid[])", [$ws, self::array($moved['pairs'] ?? [])]);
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
