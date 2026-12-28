<?php

declare(strict_types=1);

namespace Modules\Orders\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Profit\OrderProfits;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Modules\Orders\Application\BoardFilters;
use Modules\Orders\Application\OrderListFilters;
use Modules\Orders\Application\OrderRegions;
use Modules\Orders\Domain\BoardStage;
use Modules\Orders\Infrastructure\Models\OrderView;
use Modules\Workspaces\Application\TeamViews;

/**
 * Saved views of the orders list and the confirmation board: a person's own and those the team shares (TeamViews). The
 * filters are the list's or the board's own, sent back to it as they are. No search, phone or customer: a view may be
 * shared, and those name somebody.
 */
final class ViewController
{
    private const array KINDS = ['orders', 'board'];

    public function index(Request $request, TeamViews $views): JsonResponse
    {
        $kind = $request->validate(['kind' => ['sometimes', Rule::in(self::KINDS)]])['kind'] ?? 'orders';
        $userId = self::userId($request);

        return response()->json(['data' => array_map(fn (OrderView $v): array => self::present($views, $v, $userId), $views->visible(OrderView::query()->where('kind', $kind), $userId))]);
    }

    public function store(Request $request, TeamViews $views): JsonResponse
    {
        $kind = (string) ($request->validate(['kind' => ['sometimes', Rule::in(self::KINDS)]])['kind'] ?? 'orders');
        $data = self::validated($request, $kind, creating: true);
        $view = new OrderView;
        $view->fill(['user_id' => self::userId($request), 'kind' => $kind, 'name' => trim((string) $data['name']), 'filters' => $data['filters'], 'shared' => (bool) ($data['shared'] ?? false)]);
        $views->add($view, OrderView::query()->where('kind', $kind));

        return response()->json(['data' => self::present($views, $view, $view->user_id)], 201);
    }

    public function update(Request $request, string $view, TeamViews $views): JsonResponse
    {
        $model = $views->toChange(OrderView::query(), $view, self::userId($request));
        $data = self::validated($request, $model->kind, creating: false);
        if (isset($data['name'])) {
            $data['name'] = trim((string) $data['name']);
        }
        $views->save($model->fill($data), OrderView::query()->where('kind', $model->kind));

        return response()->json(['data' => self::present($views, $model, $model->user_id)]);
    }

    public function destroy(Request $request, string $view, TeamViews $views): Response
    {
        $views->delete(OrderView::query(), $view, self::userId($request), 'orders.view_deleted');

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private static function present(TeamViews $views, OrderView $view, string $userId): array
    {
        $usable = (! isset($view->filters['profit']) || app(OrderProfits::class)->visible())
            && (! isset($view->filters['risk']) || Features::enabled('risk', app(TenantContext::class)->require()))
            && OrderRegions::known($view->filters['governorate'] ?? null);

        return $views->present($view, $userId, $usable);
    }

    /** @return array<string, mixed> */
    private static function validated(Request $request, string $kind, bool $creating): array
    {
        $rules = $kind === 'board' ? ['stage' => ['sometimes', Rule::enum(BoardStage::class)], ...BoardFilters::rules('filters.')]
            : array_diff_key(OrderListFilters::rules(json: true, prefix: 'filters.'), array_flip(['q', 'phone', 'contact_id']));
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$req, ...TeamViews::NAME],
            'filters' => [$creating ? 'present' : 'sometimes', 'array:'.implode(',', array_keys($rules))],
            'shared' => ['sometimes', 'boolean'],
            ...array_combine(array_map(fn (string $key): string => 'filters.'.$key, array_keys($rules)), array_values($rules)),
        ]);

        return array_intersect_key($data, array_flip(['name', 'filters', 'shared']));
    }

    private static function userId(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : throw Problem::make(401, 'unauthenticated');
    }
}
