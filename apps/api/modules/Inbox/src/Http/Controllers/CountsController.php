<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Inbox\Application\InboxCounts;

/** Every number of the inbox's side panel in one call (W1), under the list's filters when they are sent. */
final class CountsController
{
    public function __invoke(Request $request, InboxCounts $counts): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(ConversationController::listRules());
        $filters = InboxCounts::chosen($data);

        return response()->json(['data' => $counts->forUser(ConversationController::userId($request), $filters),
            'meta' => ['refresh_after' => $filters === [] ? InboxCounts::CACHE_SECONDS : InboxCounts::FILTERED_SECONDS]]);
    }
}
