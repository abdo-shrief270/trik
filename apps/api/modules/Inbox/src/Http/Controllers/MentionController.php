<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\QueryFlag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Inbox\Infrastructure\Models\Mention;
use Modules\Inbox\Infrastructure\Models\Note;

/** The signed-in person's mentions in this workspace (#62): the feed, the unread count, marking read. */
final class MentionController
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['unread' => QueryFlag::rules()]);
        $page = Mention::query()->where('user_id', ConversationController::userId($request))
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        /** @var list<Mention> $items */
        $items = array_values($page->items());
        $bodies = Note::query()->whereIn('id', array_map(fn (Mention $m): string => $m->note_id, $items))->pluck('body', 'id');

        return CursorPage::response($page, fn (Mention $m): array => [
            'id' => $m->id,
            'note_id' => $m->note_id,
            'conversation_id' => $m->conversation_id,
            'author_id' => $m->author_id,
            'excerpt' => Str::limit((string) ($bodies[$m->note_id] ?? ''), 200),
            'read_at' => $m->read_at?->toIso8601String(),
            'created_at' => $m->created_at->toIso8601String(),
        ]);
    }

    public function count(Request $request): JsonResponse
    {
        return response()->json(['data' => ['unread' => self::unread(ConversationController::userId($request))]]);
    }

    public function read(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required_without:all', 'array', 'max:100'],
            'ids.*' => ['uuid'],
            'all' => ['sometimes', 'boolean'],
        ]);
        $userId = ConversationController::userId($request);

        Mention::query()->where('user_id', $userId)->whereNull('read_at')
            ->when(($data['all'] ?? false) !== true, fn ($q) => $q->whereIn('id', $data['ids'] ?? []))
            ->update(['read_at' => now()]);

        return response()->json(['data' => ['unread' => self::unread($userId)]]);
    }

    private static function unread(string $userId): int
    {
        return Mention::query()->where('user_id', $userId)->whereNull('read_at')->count();
    }
}
