<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Platform\Application\StaffDirectory;
use Modules\Platform\Infrastructure\Models\AuditEvent;

/** The platform audit log and the staff list, for staff with the permissions (ADR 0013 §7, §2). */
final class AuditController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'staff_user_id' => ['sometimes', 'uuid'],
            'workspace_id' => ['sometimes', 'uuid'],
            'action' => ['sometimes', 'string', 'max:80'],
        ]);

        $page = AuditEvent::query()
            ->when($filters['staff_user_id'] ?? null, fn ($q, $v) => $q->where('staff_user_id', $v))
            ->when($filters['workspace_id'] ?? null, fn ($q, $v) => $q->where('workspace_id', $v))
            ->when($filters['action'] ?? null, fn ($q, $v) => $q->where('action', $v))
            ->orderByDesc('at')
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (AuditEvent $e): array => [
            'id' => $e->id,
            'at' => $e->at->toIso8601String(),
            'actor' => $e->actor,
            'staff_user_id' => $e->staff_user_id,
            'action' => $e->action,
            'target' => $e->target_type !== null ? ['type' => $e->target_type, 'id' => $e->target_id] : null,
            'workspace_id' => $e->workspace_id,
            'organization_id' => $e->organization_id,
            'reason' => $e->reason,
            'request' => $e->request,
            'data' => $e->data,
        ]);
    }

    public function staff(StaffDirectory $staff): JsonResponse
    {
        return response()->json(['data' => $staff->active()]);
    }
}
