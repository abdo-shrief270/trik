<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use stdClass;

/**
 * One workspace's audit list for Trik HQ (ui-refresh H28): what Trik staff did to it (the platform audit log, actions
 * only, never the request rows) and what its own team did (the workspace's audit log), merged, newest first. Both logs
 * are append-only and live on the catalog. Shown: when, who, the action, its reason (staff) and a summary of plain facts
 * (PlatformAudit::dataSummary), and the network (a.b.*.*); never the raw data, a full IP or a user agent.
 */
final class WorkspaceAudit
{
    public const array WHO = ['all', 'staff', 'team'];

    public function __construct(private readonly TenantContext $tenant) {}

    /** @return CursorPaginator<int, stdClass> */
    public function page(string $workspaceId, string $who, ?string $action, ?int $days, int $perPage, ?Cursor $cursor): CursorPaginator
    {
        $since = $days !== null ? now()->subDays($days) : null;

        // inside the workspace: its audit log has row-level security
        return $this->tenant->run($workspaceId, function () use ($workspaceId, $who, $action, $since, $perPage, $cursor): CursorPaginator {
            $staff = Catalog::table('platform_audit_events as p')
                ->where('p.workspace_id', $workspaceId)->where('p.action', '<>', 'request')
                ->when($action !== null, fn (Builder $b) => $b->where('p.action', $action))
                ->when($since !== null, fn (Builder $b) => $b->where('p.at', '>=', $since))
                ->selectRaw("p.id, p.at, 'staff' as source, p.action, p.actor as actor_name, null::varchar as actor_role, p.reason, p.data, p.request->>'ip' as ip, p.target_type, p.target_id, null::uuid as subject_user_id");
            $team = Catalog::table('workspaces_audit_events as a')
                ->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
                ->leftJoin('workspaces_members as m', fn ($j) => $j->on('m.user_id', '=', 'a.actor_id')->on('m.workspace_id', '=', 'a.workspace_id'))
                ->where('a.workspace_id', $workspaceId)
                ->when($action !== null, fn (Builder $b) => $b->where('a.action', $action))
                ->when($since !== null, fn (Builder $b) => $b->where('a.created_at', '>=', $since))
                ->selectRaw("a.id, a.created_at as at, 'team' as source, a.action, u.name as actor_name, m.role::varchar as actor_role, null::varchar as reason, coalesce(a.data, '{}'::jsonb) as data, a.ip, null::varchar as target_type, null::varchar as target_id, a.subject_user_id");

            $union = match ($who) {
                'staff' => $staff,
                'team' => $team,
                default => $staff->unionAll($team),
            };

            /** @var CursorPaginator<int, stdClass> */
            return Catalog::connection()->query()->fromSub($union, 'e')->select('e.*')
                ->orderByDesc('e.at')->orderByDesc('e.id')
                ->cursorPaginate($perPage, cursor: $cursor);
        });
    }

    /** @return array<string, mixed> */
    public static function present(stdClass $e): array
    {
        $data = (array) json_decode((string) $e->data, true);

        return [
            'id' => (string) $e->id,
            'at' => Carbon::parse((string) $e->at)->utc()->toIso8601String(),
            'source' => (string) $e->source,
            'action' => (string) $e->action,
            'actor' => $e->actor_name !== null ? (string) $e->actor_name : null,
            'actor_role' => $e->actor_role !== null ? (string) $e->actor_role : null,
            'reason' => $e->reason !== null ? (string) $e->reason : null,
            'target' => $e->target_type !== null ? ['type' => (string) $e->target_type, 'id' => (string) $e->target_id] : null,
            'subject_user_id' => $e->subject_user_id !== null ? (string) $e->subject_user_id : null,
            'data_summary' => (object) PlatformAudit::dataSummary($data),
            'network' => $e->ip !== null && $e->ip !== '' ? UserDirectory::network((string) $e->ip) : null,
        ];
    }
}
