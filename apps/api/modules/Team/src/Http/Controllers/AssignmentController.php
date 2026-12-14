<?php

declare(strict_types=1);

namespace Modules\Team\Http\Controllers;

use App\Support\Http\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Team\Infrastructure\Models\AssignmentEvent;

/** A conversation's assignment timeline (#58), newest first. */
final class AssignmentController
{
    public function index(Request $request, string $conversation, ConversationRouting $conversations): JsonResponse
    {
        abort_if($conversations->find($conversation) === null, 404);

        $page = AssignmentEvent::query()
            ->where('conversation_id', $conversation)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (AssignmentEvent $e): array => [
            'id' => $e->id,
            'assignee_id' => $e->assignee_id,
            'previous_assignee_id' => $e->previous_assignee_id,
            'team_id' => $e->team_id,
            'previous_team_id' => $e->previous_team_id,
            'source' => $e->source,
            'reason' => $e->reason,
            'actor_id' => $e->actor_id,
            'at' => $e->created_at->toIso8601String(),
        ]);
    }
}
