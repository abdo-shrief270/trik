<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Modules\Inbox\Application\ConversationFilters;
use Modules\Inbox\Infrastructure\Models\SavedView;
use Modules\Workspaces\Application\TeamViews;

/** Saved views (#57): a person's named sets of list filters and the list's order, and those the team shares (TeamViews). */
final class ViewController
{
    public function index(Request $request, TeamViews $views, ConversationFilters $filters): JsonResponse
    {
        $userId = ConversationController::userId($request);

        return response()->json(['data' => array_map(fn (SavedView $v): array => $views->present($v, $userId, $filters->usable($v->filters)),
            $views->visible(SavedView::query(), $userId))]);
    }

    public function store(Request $request, TeamViews $views, ConversationFilters $filters): JsonResponse
    {
        $data = self::validated($request, creating: true);
        $view = new SavedView;
        $view->fill(['user_id' => ConversationController::userId($request), 'name' => trim((string) $data['name']), 'filters' => $data['filters'],
            'sort' => $data['sort'] ?? 'newest', 'shared' => (bool) ($data['shared'] ?? false)]);
        $views->add($view, SavedView::query());

        return response()->json(['data' => $views->present($view, $view->user_id, $filters->usable($view->filters))], 201);
    }

    public function update(Request $request, string $view, TeamViews $views, ConversationFilters $filters): JsonResponse
    {
        $data = self::validated($request, creating: false);
        $model = $views->toChange(SavedView::query(), $view, ConversationController::userId($request));
        if (isset($data['name'])) {
            $data['name'] = trim((string) $data['name']);
        }
        $views->save($model->fill($data), SavedView::query());

        return response()->json(['data' => $views->present($model, $model->user_id, $filters->usable($model->filters))]);
    }

    public function destroy(Request $request, string $view, TeamViews $views): Response
    {
        $views->delete(SavedView::query(), $view, ConversationController::userId($request), 'inbox.view_deleted');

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
            'shared' => ['sometimes', 'boolean'],
            ...ConversationFilters::rules('filters.', json: true),
        ]);

        return array_intersect_key($data, array_flip(['name', 'filters', 'sort', 'shared']));
    }
}
