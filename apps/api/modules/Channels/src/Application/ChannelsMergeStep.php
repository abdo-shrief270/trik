<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Contacts\ContactMergeStep;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use stdClass;

/** A customer merge (#273): clicks, touches and order attributions follow the customer. */
final class ChannelsMergeStep implements ContactMergeStep
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function merge(string $sourceId, string $targetId, ?array $conversation): array
    {
        $ws = $this->tenant->require();
        $moved = [];
        foreach (['clicks' => 'channels_clicks', 'touches' => 'channels_touches'] as $key => $table) {
            $moved[$key] = self::ids(DB::select("update {$table} set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid returning id", [$targetId, $ws, $sourceId]));
        }
        $moved['attributions'] = self::ids(DB::select('update channels_attributions set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid returning order_id as id', [$targetId, $ws, $sourceId]));

        return $moved;
    }

    public function undo(string $sourceId, string $targetId, ?array $conversation, array $moved): void
    {
        $ws = $this->tenant->require();
        foreach (['clicks' => 'channels_clicks', 'touches' => 'channels_touches'] as $key => $table) {
            DB::update("update {$table} set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid and id = any(?::uuid[])", [$sourceId, $ws, $targetId, self::array($moved[$key] ?? [])]);
        }
        DB::update('update channels_attributions set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid and order_id = any(?::uuid[])', [$sourceId, $ws, $targetId, self::array($moved['attributions'] ?? [])]);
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
