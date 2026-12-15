<?php

declare(strict_types=1);

namespace Modules\Channels\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Channels\Application\ConversationSources;

/** Where a conversation's customer came from (#139, #243), for the inbox's customer panel. */
final class SourceController
{
    public function __invoke(string $conversation, ConversationSources $sources): JsonResponse
    {
        return response()->json(['data' => $sources->forConversation($conversation)]);
    }
}
