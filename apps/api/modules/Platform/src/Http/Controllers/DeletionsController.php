<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Platform\Application\WorkspaceDeletions;
use Modules\Platform\Infrastructure\Models\WorkspaceDeletion;

/** Deleting a workspace (#427): request, approve, cancel, and the list. See WorkspaceDeletions. */
final class DeletionsController
{
    public function index(Request $request, WorkspaceDeletions $deletions): JsonResponse
    {
        $status = $request->validate(['status' => ['sometimes', Rule::in(['open', 'requested', 'scheduled', 'cancelled', 'done'])]])['status'] ?? null;
        $page = $deletions->list($status, CursorPage::perPage($request), CursorPage::cursor($request, ['requested_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (WorkspaceDeletion $d): array => $deletions->present($d));
    }

    public function store(Request $request, string $workspace, WorkspaceDeletions $deletions): JsonResponse
    {
        if (! Str::isUuid($workspace)) {
            throw Problem::notFound();
        }
        $in = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'confirm_name' => ['required', 'string', 'max:255'],
        ]);

        return response()->json(['data' => $deletions->present($deletions->request($workspace, $in['reason'], $in['confirm_name']))], 201);
    }

    /** Counts of what the deletion removes, before an owner approves it (ui-refresh H10). */
    public function impact(string $deletion, WorkspaceDeletions $deletions): JsonResponse
    {
        return response()->json(['data' => $deletions->impact($this->id($deletion))]);
    }

    public function approve(string $deletion, WorkspaceDeletions $deletions): JsonResponse
    {
        return response()->json(['data' => $deletions->present($deletions->approve($this->id($deletion)))]);
    }

    public function cancel(Request $request, string $deletion, WorkspaceDeletions $deletions): JsonResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return response()->json(['data' => $deletions->present($deletions->cancel($this->id($deletion), $reason))]);
    }

    private function id(string $id): string
    {
        return Str::isUuid($id) ? $id : throw Problem::notFound();
    }
}
