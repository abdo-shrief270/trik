<?php

declare(strict_types=1);

namespace Modules\Ai\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Ai\Application\Knowledge;
use Modules\Ai\Application\Retriever;
use Modules\Ai\Infrastructure\Models\KnowledgeSource;

/** The agent's knowledge (#256). */
final class KnowledgeController
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['kind' => ['sometimes', Rule::in(['url', 'document', 'faq', 'answer'])], 'status' => ['sometimes', Rule::in(['pending', 'ready', 'failed'])]]);
        $page = KnowledgeSource::query()
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')->toString()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (KnowledgeSource $s): array => $s->toApi());
    }

    public function store(Request $request, Knowledge $knowledge): JsonResponse
    {
        /** @var array{kind: string, title?: string|null, url?: string|null, media_id?: string|null, question?: string|null, answer?: string|null} $data */
        $data = $request->validate([
            'kind' => ['required', Rule::in(['url', 'document', 'faq'])],
            'title' => ['nullable', 'string', 'max:255'],
            'url' => ['required_if:kind,url', 'nullable', 'string', 'max:2048'],
            'media_id' => ['required_if:kind,document', 'nullable', 'uuid'],
            'question' => ['required_if:kind,faq', 'nullable', 'string', 'max:2000'],
            'answer' => ['required_if:kind,faq', 'nullable', 'string', 'max:4000'],
        ]);
        $source = $knowledge->add($data, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => $source->toApi()], 201);
    }

    public function refresh(Request $request, string $source, Knowledge $knowledge): JsonResponse
    {
        return response()->json(['data' => $knowledge->refresh(self::find($source), (string) $request->user()?->getAuthIdentifier())->toApi()], 202);
    }

    public function destroy(Request $request, string $source, Knowledge $knowledge): JsonResponse
    {
        $knowledge->remove(self::find($source), (string) $request->user()?->getAuthIdentifier());

        return response()->json(null, 204);
    }

    /** What the agent would read for a question (to test the knowledge). */
    public function search(Request $request, Retriever $retriever): JsonResponse
    {
        $data = $request->validate(['query' => ['required', 'string', 'max:1000']]);

        return response()->json(['data' => $retriever->search((string) $data['query'])]);
    }

    private static function find(string $id): KnowledgeSource
    {
        $source = Str::isUuid($id) ? KnowledgeSource::query()->find($id) : null;

        return $source ?? throw Problem::notFound();
    }
}
