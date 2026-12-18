<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Contacts\ContactMergeStep;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use stdClass;

/** A customer merge (#273): the welcome/away cooldown follows the customer; a folded conversation's assignment timeline and missed response targets, coaching notes and quality reviews follow it. */
final class TeamMergeStep implements ContactMergeStep
{
    /** Rows that follow a folded conversation (coaching notes and quality reviews about it too, WP27). */
    private const array BY_CONVERSATION = ['assignments' => 'team_assignment_events', 'breaches' => 'team_response_breaches', 'coaching' => 'team_coaching_notes', 'reviews' => 'team_quality_reviews'];

    public function __construct(private readonly TenantContext $tenant) {}

    public function merge(string $sourceId, string $targetId, ?array $conversation): array
    {
        $ws = $this->tenant->require();
        $moved = ['auto_messages' => self::ids(DB::select('update team_auto_messages set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid returning id', [$targetId, $ws, $sourceId]))];
        if ($conversation !== null) {
            foreach (self::BY_CONVERSATION as $key => $table) {
                $moved[$key] = self::ids(DB::select("update {$table} set conversation_id = ?::uuid where workspace_id = ?::uuid and conversation_id = ?::uuid returning id", [$conversation['into'], $ws, $conversation['from']]));
            }
        }

        return $moved;
    }

    public function undo(string $sourceId, string $targetId, ?array $conversation, array $moved): void
    {
        $ws = $this->tenant->require();
        DB::update('update team_auto_messages set contact_id = ?::uuid where workspace_id = ?::uuid and contact_id = ?::uuid and id = any(?::uuid[])', [$sourceId, $ws, $targetId, self::array($moved['auto_messages'] ?? [])]);
        if ($conversation !== null) {
            foreach (self::BY_CONVERSATION as $key => $table) {
                DB::update("update {$table} set conversation_id = ?::uuid where workspace_id = ?::uuid and conversation_id = ?::uuid and id = any(?::uuid[])", [$conversation['from'], $ws, $conversation['into'], self::array($moved[$key] ?? [])]);
            }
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
