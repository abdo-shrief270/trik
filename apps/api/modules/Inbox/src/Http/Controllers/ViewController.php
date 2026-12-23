<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Inbox\Application\ConversationFilters;
use Modules\Inbox\Infrastructure\Models\SavedView;

/** Saved views (#57): a person's named sets of list filters and the list's order, theirs alone. */
final class ViewController
{
    public const int MAX_PER_PERSON = 20;

    public function index(Request $request): JsonResponse
    {
        $views = SavedView::query()->where('user_id', ConversationController::userId($request))->orderBy('name')->get();

        return response()->json(['data' => $views->map(fn (SavedView $v): array => $v->toApi())->values()->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = self::validated($request, creating: true);
        $userId = ConversationController::userId($request);
        if (SavedView::query()->where('user_id', $userId)->count() >= self::MAX_PER_PERSON) {
            throw Problem::unprocessable('too-many-views', 'You have '.self::MAX_PER_PERSON.' saved views already. Delete one first.');
        }
        $view = new SavedView;
        $view->fill(['user_id' => $userId, 'name' => trim((string) $data['name']), 'filters' => $data['filters'], 'sort' => $data['sort'] ?? 'newest']);
        self::save($view);

        return response()->json(['data' => $view->toApi()], 201);
    }

    public function update(Request $request, string $view): JsonResponse
    {
        $data = self::validated($request, creating: false);
        $model = SavedView::query()->where('user_id', ConversationController::userId($request))->findOrFail($view);
        if (isset($data['name'])) {
            $model->name = trim((string) $data['name']);
        }
        if (array_key_exists('filters', $data)) {
            $model->filters = $data['filters'];
        }
        if (isset($data['sort'])) {
            $model->sort = $data['sort'];
        }
        self::save($model);

        return response()->json(['data' => $model->toApi()]);
    }

    public function destroy(Request $request, string $view): Response
    {
        SavedView::query()->where('user_id', ConversationController::userId($request))->findOrFail($view)->delete();

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private static function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$req, 'string', 'max:60', 'regex:/\S/u'],
            'filters' => [$creating ? 'present' : 'sometimes', 'array:'.implode(',', ConversationFilters::KEYS)],
            'sort' => ['sometimes', Rule::in(ConversationFilters::SORTS)],
            ...ConversationFilters::rules('filters.', json: true),
        ]);
        if (isset($data['filters'])) {
            /** @var array<string, mixed> $filters */
            $filters = $data['filters'];
            ConversationFilters::check($filters, 'filters.assignee');
            $data['filters'] = array_intersect_key($filters, array_flip(ConversationFilters::KEYS));
        }

        return $data;
    }

    private static function save(SavedView $view): void
    {
        try {
            DB::transaction(fn () => $view->save());
        } catch (UniqueConstraintViolationException) {
            throw Problem::conflict('view-exists', 'You already have a view with that name.');
        }
    }
}
