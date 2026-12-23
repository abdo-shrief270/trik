<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Workspaces\Application\AuditLog;

/**
 * The contact's own activity (contacts_events, append-only: profile edits, block, flag, import), for its timeline (#77),
 * and the team's audit log for the same actions (after commit: the log lives in the catalog). Neither holds personal
 * data beyond what the team typed as a reason: edits list field names, not values.
 */
final class ContactActivity
{
    public function __construct(private readonly TenantContext $tenant, private readonly AuditLog $audit) {}

    /** @param array<string, mixed> $data */
    public function record(string $contactId, string $type, ?string $actorId, array $data = []): void
    {
        DB::table('contacts_events')->insert([
            'id' => (string) Str::uuid7(),
            'workspace_id' => $this->tenant->require(),
            'contact_id' => $contactId,
            'type' => $type,
            'actor_id' => $actorId,
            'data' => $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]); // created_at: the database's clock, with microseconds
    }

    /** @param array<string, mixed> $data */
    public function audit(string $action, ?string $actorId, array $data = []): void
    {
        $workspaceId = $this->tenant->require();
        DB::afterCommit(fn () => $this->audit->workspace($workspaceId, $action, $actorId, null, $data));
    }

    /**
     * The contact's events for the timeline, newest first, keyset on (created_at, id): one query, filtered by the active
     * workspace as well as row-level security, the merged contacts' lookup included (follow-up 2026-12-22).
     *
     * @param  array{0: CarbonImmutable, 1: string}|null  $before
     * @return list<array{id: string, type: string, at: CarbonImmutable, actor_id: string|null, data: array<string, mixed>}>
     */
    public function forContact(string $contactId, ?array $before, int $limit): array
    {
        $rows = DB::select(
            // a merged customer's timeline includes the contacts merged into them (#273)
            'select id, type, actor_id, data, created_at from contacts_events where workspace_id = ?::uuid'
            .' and contact_id in (select c.id from contacts_contacts c where c.workspace_id = ?::uuid and (c.id = ?::uuid or c.merged_into_id = ?::uuid))'
            .($before !== null ? ' and (created_at, id) < (?::timestamptz, ?::uuid)' : '')
            .' order by created_at desc, id desc limit ?',
            [$this->tenant->require(), $this->tenant->require(), $contactId, $contactId, ...($before !== null ? [$before[0]->format('Y-m-d H:i:s.uP'), $before[1]] : []), $limit],
        );

        return array_values(array_map(function (object $row): array {
            $r = get_object_vars($row);
            $data = is_string($r['data']) ? json_decode($r['data'], true) : null;

            return [
                'id' => (string) $r['id'],
                'type' => 'contact_'.$r['type'],
                'at' => CarbonImmutable::parse((string) $r['created_at'])->utc(),
                'actor_id' => $r['actor_id'] !== null ? (string) $r['actor_id'] : null,
                'data' => is_array($data) ? $data : [],
            ];
        }, $rows));
    }
}
