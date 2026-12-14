<?php

declare(strict_types=1);

namespace Modules\Workspaces\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Identity\UserLookup;
use App\Support\Sharding\Catalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Workspaces\Domain\AuditActions;

final class WorkspaceAuditController
{
    /**
     * The workspace's audit log, newest first (RLS keeps it to this workspace). Filters (#87): `actor` (a user id),
     * `action` (one action, or a group as `member.*`), `from` and `to` (date-times, inclusive). The cursor pages
     * through the same filters: send them again with it.
     */
    public function index(Request $request, UserLookup $users): JsonResponse
    {
        $data = $request->validate([
            'actor' => ['sometimes', 'uuid'],
            'action' => ['sometimes', 'string', 'max:60', 'regex:/^[a-z_]+(\.[a-z_]+|\.\*)$/'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ]);
        $action = $data['action'] ?? null;
        $from = isset($data['from']) ? Carbon::parse($data['from'])->utc() : null;
        $to = isset($data['to']) ? Carbon::parse($data['to'])->utc() : null;
        if ($from !== null && $to !== null && $to->lessThan($from)) {
            throw Problem::invalid(['to' => ['The end must not be before the start.']]);
        }

        $page = Catalog::table('workspaces_audit_events')
            ->when(isset($data['actor']), fn ($q) => $q->where('actor_id', $data['actor']))
            ->when($action !== null && str_ends_with($action, '.*'), fn ($q) => $q->where('action', 'like', addcslashes(substr((string) $action, 0, -1), '%_\\').'%')) // `_` is a wildcard in like
            ->when($action !== null && ! str_ends_with($action, '.*'), fn ($q) => $q->where('action', $action))
            ->when($from !== null, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('created_at', '<=', $to))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return AuditPresenter::page($page, $users);
    }

    /** Every action the log can hold, with its name in Arabic and English (the audit screen's labels and filter). */
    public function actions(): JsonResponse
    {
        $actions = [];
        foreach (AuditActions::all() as $action => $label) {
            $actions[] = ['action' => $action, 'group' => explode('.', $action)[0], 'label' => $label];
        }

        return response()->json(['data' => $actions]);
    }
}
