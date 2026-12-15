<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Modules\Inbox\Application\InboxNotes;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Inbox\Infrastructure\Models\Note;

/** Internal notes on a conversation (#62). */
final class NoteController
{
    public function index(Request $request, string $conversation): JsonResponse
    {
        $model = Conversation::query()->findOrFail($conversation);
        $page = Note::query()->where('conversation_id', $model->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (Note $n): array => $n->toApi());
    }

    public function store(Request $request, string $conversation, InboxNotes $notes): JsonResponse
    {
        $data = $request->validate(self::rules(required: true));
        $model = Conversation::query()->findOrFail($conversation);
        /** @var list<string> $mentions */
        $mentions = array_values($data['mentions'] ?? []);

        return response()->json(['data' => $notes->create($model, ConversationController::userId($request), trim((string) $data['body']), $mentions)->toApi()], 201);
    }

    public function update(Request $request, string $note, InboxNotes $notes): JsonResponse
    {
        $data = $request->validate(self::rules(required: false));
        /** @var list<string>|null $mentions */
        $mentions = array_key_exists('mentions', $data) ? array_values($data['mentions'] ?? []) : null;
        $body = isset($data['body']) ? trim((string) $data['body']) : null;

        return response()->json(['data' => $notes->update(Note::query()->findOrFail($note), ConversationController::userId($request), $body, $mentions)->toApi()]);
    }

    public function destroy(Request $request, string $note, InboxNotes $notes): Response
    {
        $notes->delete(Note::query()->findOrFail($note), ConversationController::userId($request), Gate::allows('inbox.notes.delete_any'));

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private static function rules(bool $required): array
    {
        return [
            'body' => [$required ? 'required' : 'sometimes', 'string', 'max:4000', 'regex:/\S/u'],
            'mentions' => ['sometimes', 'nullable', 'array', 'max:'.InboxNotes::MAX_MENTIONS],
            'mentions.*' => ['uuid', 'distinct'],
        ];
    }
}
