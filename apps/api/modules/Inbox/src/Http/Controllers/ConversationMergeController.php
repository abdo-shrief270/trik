<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Contacts\Application\ContactMerges;
use Modules\Inbox\Infrastructure\Models\Conversation;

/**
 * Merging two conversations of one customer across numbers or channels (#236): the other conversation's customer is
 * merged into this one's (Contacts ContactMerges, #273), so the history of both numbers reads as one conversation and
 * new messages from either number land here. Undo through the customer's merges (`/contacts/merges/{id}/undo`).
 */
final class ConversationMergeController
{
    public function __invoke(Request $request, string $conversation, ContactMerges $merges): JsonResponse
    {
        $data = $request->validate(['conversation_id' => ['required', 'uuid']]);
        $into = Conversation::query()->whereKey($conversation)->first() ?? throw Problem::notFound();
        $from = Conversation::query()->whereKey($data['conversation_id'])->first()
            ?? throw Problem::invalid(['conversation_id' => ['Not a conversation of this workspace.']]);
        if ($from->id === $into->id) {
            throw Problem::invalid(['conversation_id' => ['Pick another conversation.']]);
        }
        // Messenger, Instagram and website chat people (WP26) have no customer to merge: they are linked to one instead
        if ($into->contact_id === null || $from->contact_id === null) {
            throw Problem::invalid(['conversation_id' => ['Only WhatsApp conversations are merged. Link a Messenger, Instagram or website chat person to the customer instead.']]);
        }
        $id = $request->user()?->getAuthIdentifier();
        $merge = $merges->merge($into->contact_id, $from->contact_id, is_string($id) ? $id : null);

        return response()->json(['data' => [
            'id' => $merge['id'],
            'target_id' => $merge['target_id'],
            'source_id' => $merge['source_id'],
            'conversation_id' => $into->id,
            'undo_until' => $merge['undo_until']->utc()->toIso8601String(),
        ]], 201);
    }
}
