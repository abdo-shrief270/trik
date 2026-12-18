<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Contacts\ContactMergeStep;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use stdClass;

/** A customer merge (#273): runs follow the customer; a live run of the source where the target has one in the same automation ends (`merged`). */
final class AutomationsMergeStep implements ContactMergeStep
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function merge(string $sourceId, string $targetId, ?array $conversation): array
    {
        $ws = $this->tenant->require();
        // a live run of the source in an automation where the target has one too ends (one live run per customer)
        $ended = self::ids(DB::select(
            "update automations_runs r set status = 'exited', exit_reason = 'merged', next_at = null, finished_at = now(), updated_at = now()"
            ." where r.workspace_id = ?::uuid and r.contact_id = ?::uuid and r.status in ('running', 'waiting') and exists ("
            ." select 1 from automations_runs t where t.automation_id = r.automation_id and t.contact_id = ?::uuid and t.status in ('running', 'waiting')) returning r.id",
            [$ws, $sourceId, $targetId],
        ));

        return ['ended' => $ended, 'runs' => self::ids(DB::select('update automations_runs set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid returning id', [$targetId, $ws, $sourceId]))];
    }

    public function undo(string $sourceId, string $targetId, ?array $conversation, array $moved): void
    {
        $ws = $this->tenant->require();
        // runs ended by the merge stay ended (their next step may already have gone to the target)
        DB::update('update automations_runs set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid and id = any(?::uuid[])', [$sourceId, $ws, $targetId, self::array($moved['runs'] ?? [])]);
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
