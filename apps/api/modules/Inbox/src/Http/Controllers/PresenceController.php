<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Inbox\Application\InboxLimits;
use Modules\Inbox\Application\Presence;
use Modules\Inbox\Infrastructure\Models\Conversation;

/** Who is viewing or typing in a conversation (#63). */
final class PresenceController
{
    public function show(string $conversation, Presence $presence, TenantContext $tenant): JsonResponse
    {
        $model = Conversation::query()->findOrFail($conversation);

        return response()->json(['data' => $presence->current($tenant->require(), $model->id)]);
    }

    public function store(Request $request, string $conversation, Presence $presence, InboxLimits $limits, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate(['state' => ['required', 'in:viewing,typing,left']]);
        $userId = ConversationController::userId($request);
        $limits->hit('presence', $tenant->require(), $userId, InboxLimits::HEARTBEATS_PER_MINUTE);
        $model = Conversation::query()->findOrFail($conversation);

        return response()->json(['data' => $presence->beat($tenant->require(), $model->id, $userId, (string) $data['state'])]);
    }
}
