<?php

declare(strict_types=1);

namespace Modules\Workspaces\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Identity\UserLookup;
use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardMirror;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Workspaces\Application\ActiveOrganization;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Domain\OrganizationAuditActions;
use Modules\Workspaces\Infrastructure\Models\Organization;
use Modules\Workspaces\Infrastructure\Models\Workspace;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;
use Modules\Workspaces\Infrastructure\OrganizationPermissions;

final class OrganizationController
{
    public function show(ActiveOrganization $active): JsonResponse
    {
        $org = Organization::query()->findOrFail($active->id());
        $role = $active->role();

        return response()->json(['data' => [
            'id' => $org->id,
            'name' => $org->name,
            'role' => $role?->value,
            'permissions' => OrganizationPermissions::registry()->expand($role?->grants() ?? []),
        ]]);
    }

    public function update(Request $request, ActiveOrganization $active, AuditLog $audit, ShardMirror $mirror): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $org = Organization::query()->findOrFail($active->id());
        $from = $org->name;
        $org->forceFill(['name' => $data['name']])->save();
        $mirror->organization($org->id);
        $audit->organization($org->id, 'organization.renamed', (string) $request->user()?->getAuthIdentifier(), data: ['from' => $from, 'to' => $org->name]);

        return response()->json(['data' => ['id' => $org->id, 'name' => $org->name]]);
    }

    /** Names of every workspace in the organization (no data), and whether the caller is in each. */
    public function workspaces(Request $request, ActiveOrganization $active): JsonResponse
    {
        $mine = WorkspaceMember::query()->where('user_id', (string) $request->user()?->getAuthIdentifier())->pluck('role', 'workspace_id');

        $rows = Workspace::query()->where('organization_id', $active->id())->orderBy('created_at')->orderBy('id')->get(['id', 'name', 'slug']);

        return response()->json(['data' => $rows->map(fn (Workspace $w): array => [
            'id' => $w->id,
            'name' => $w->name,
            'slug' => $w->slug,
            'my_role' => $mine->get($w->id)?->value,
        ])->values()]);
    }

    /**
     * The organization's audit log (#373), newest first. Filters: `actor` (a user id), `workspace` (a workspace id),
     * `action` (one action, or a group as `workspace.*`), `from` and `to` (date-times, inclusive); send them again with
     * the cursor.
     */
    public function audit(Request $request, ActiveOrganization $active, UserLookup $users): JsonResponse
    {
        $data = $request->validate([
            'actor' => ['sometimes', 'uuid'],
            'workspace' => ['sometimes', 'uuid'],
            'action' => ['sometimes', 'string', 'max:60', 'regex:/^[a-z_]+(\.[a-z_]+)*(\.\*)?$/'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ]);
        $action = $data['action'] ?? null;
        $from = isset($data['from']) ? Carbon::parse($data['from'])->utc() : null;
        $to = isset($data['to']) ? Carbon::parse($data['to'])->utc() : null;
        if ($from !== null && $to !== null && $to->lessThan($from)) {
            throw Problem::invalid(['to' => ['The end must not be before the start.']]);
        }

        $page = Catalog::table('workspaces_organization_audit_events')
            ->where('organization_id', $active->id())
            ->when(isset($data['actor']), fn ($q) => $q->where('actor_id', $data['actor']))
            ->when(isset($data['workspace']), fn ($q) => $q->where('subject_workspace_id', $data['workspace']))
            ->when($action !== null && str_ends_with($action, '.*'), fn ($q) => $q->where('action', 'like', addcslashes(substr((string) $action, 0, -1), '%_\\').'%'))
            ->when($action !== null && ! str_ends_with($action, '.*'), fn ($q) => $q->where('action', $action))
            ->when($from !== null, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('created_at', '<=', $to))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return AuditPresenter::page($page, $users);
    }

    /** Every action the organization log can hold, with its name in Arabic and English. */
    public function auditActions(): JsonResponse
    {
        $actions = [];
        foreach (OrganizationAuditActions::all() as $action => $label) {
            $actions[] = ['action' => $action, 'group' => explode('.', $action)[0], 'label' => $label];
        }

        return response()->json(['data' => $actions]);
    }
}
