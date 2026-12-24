<?php

declare(strict_types=1);

namespace Modules\Channels\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\QueryFlag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Modules\Channels\Application\ChatLinkPresenter;
use Modules\Channels\Application\ChatLinks;
use Modules\Channels\Domain\ChatLinkSource;
use Modules\Channels\Infrastructure\Models\ChatLink;

/** Chat links (#139, #243): the seller's tracked links and their numbers. */
final class ChatLinkController
{
    public function index(Request $request, ChatLinkPresenter $presenter): JsonResponse
    {
        $request->validate(['active' => QueryFlag::rules()]);
        $page = ChatLink::query()
            ->when($request->has('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));
        $presented = [];
        foreach ($presenter->many(array_values($page->items())) as $item) {
            $presented[(string) $item['id']] = $item;
        }

        return CursorPage::response($page, fn (ChatLink $l): array => $presented[$l->id]);
    }

    public function store(Request $request, ChatLinks $links, ChatLinkPresenter $presenter): JsonResponse
    {
        /** @var array{name: string, number_id?: string, message: array{ar?: string|null, en?: string|null}, source?: string|null, utm?: array{source?: string|null, medium?: string|null, campaign?: string|null}, campaign_id?: string|null, active?: bool} $data */
        $data = $request->validate(self::rules(true));

        return response()->json(['data' => $presenter->one($links->create($data, self::userId($request)))], 201);
    }

    public function show(string $link, ChatLinkPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one(ChatLink::query()->findOrFail($link))]);
    }

    public function update(Request $request, string $link, ChatLinks $links, ChatLinkPresenter $presenter): JsonResponse
    {
        ChatLink::query()->findOrFail($link);
        /** @var array{name?: string, number_id?: string, message?: array{ar?: string|null, en?: string|null}, source?: string|null, utm?: array{source?: string|null, medium?: string|null, campaign?: string|null}, campaign_id?: string|null, active?: bool} $data */
        $data = $request->validate(self::rules(false));

        return response()->json(['data' => $presenter->one($links->update($link, $data, self::userId($request)))]);
    }

    public function destroy(Request $request, string $link, ChatLinks $links): Response
    {
        $links->delete($link, self::userId($request));

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private static function rules(bool $creating): array
    {
        $presence = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'max:80'],
            'number_id' => ['sometimes', 'uuid'],
            'message' => [$presence, 'array:ar,en'],
            'message.ar' => ['sometimes', 'nullable', 'string', 'max:500'],
            'message.en' => ['sometimes', 'nullable', 'string', 'max:500'],
            'source' => ['sometimes', 'nullable', Rule::enum(ChatLinkSource::class)],
            'utm' => ['sometimes', 'array:source,medium,campaign'],
            'utm.*' => ['nullable', 'string', 'max:100'],
            'campaign_id' => ['sometimes', 'nullable', 'uuid'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
