<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Inbox\Application\InboxCounts;

/** Every number of the inbox's side panel in one call (W1). */
final class CountsController
{
    public function __invoke(Request $request, InboxCounts $counts): JsonResponse
    {
        return response()->json(['data' => $counts->forUser(ConversationController::userId($request)),
            'meta' => ['refresh_after' => InboxCounts::CACHE_SECONDS]]);
    }
}
