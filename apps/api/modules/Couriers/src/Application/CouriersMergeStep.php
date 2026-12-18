<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Contacts\ContactMergeStep;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use stdClass;

/** A customer merge (#273): return and exchange requests keep naming the customer (their copy of the order's contact). */
final class CouriersMergeStep implements ContactMergeStep
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function merge(string $sourceId, string $targetId, ?array $conversation): array
    {
        $ws = $this->tenant->require();

        return ['returns' => array_values(array_map(fn (stdClass $r): string => (string) $r->id, DB::select(
            'update couriers_returns set contact_id = ?::uuid, updated_at = now() where workspace_id = ?::uuid and contact_id = ?::uuid returning id',
            [$targetId, $ws, $sourceId],
        )))];
    }

    public function undo(string $sourceId, string $targetId, ?array $conversation, array $moved): void
    {
        $ids = array_filter(is_array($moved['returns'] ?? null) ? $moved['returns'] : [], fn (mixed $id): bool => is_string($id) && preg_match('/^[0-9a-f-]{36}$/', $id) === 1);
        DB::update('update couriers_returns set contact_id = ?::uuid, updated_at = now() where workspace_id = ?::uuid and contact_id = ?::uuid and id = any(?::uuid[])',
            [$sourceId, $this->tenant->require(), $targetId, '{'.implode(',', $ids).'}']);
    }
}
