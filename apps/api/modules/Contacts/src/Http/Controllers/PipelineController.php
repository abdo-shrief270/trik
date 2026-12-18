<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Contacts\Application\CrmPresenter;
use Modules\Contacts\Application\Pipeline;
use Modules\Contacts\Infrastructure\Models\Deal;
use Modules\Contacts\Infrastructure\Models\LostReason;
use Modules\Contacts\Infrastructure\Models\PipelineStage;

/** The sales pipeline (#270): stages, lost reasons (#271), deals as a list or a board, and the won/lost report. */
final class PipelineController
{
    /** The stages (with their deals' count and value: the board's columns) and the lost reasons. */
    public function show(Pipeline $pipeline): JsonResponse
    {
        $stages = $pipeline->stages();
        $totals = $pipeline->totals();

        return response()->json(['data' => [
            'stages' => array_map(fn (PipelineStage $s): array => CrmPresenter::stage($s, $totals[$s->id]['count'] ?? 0, $totals[$s->id]['value'] ?? 0), $stages),
            'lost_reasons' => array_map(fn (LostReason $r): array => CrmPresenter::reason($r), $pipeline->reasons()),
        ]]);
    }

    public function updateStages(Request $request, Pipeline $pipeline): JsonResponse
    {
        $data = $request->validate([
            'stages' => ['required', 'array', 'min:1', 'max:'.(int) config('contacts.pipeline.max_stages', 20)],
            'stages.*' => ['array:id,name,kind'],
            'stages.*.id' => ['sometimes', 'nullable', 'uuid', 'distinct'],
            'stages.*.name' => ['required', 'string', 'min:1', 'max:60'],
            'stages.*.kind' => ['required', Rule::in(['open', 'won', 'lost'])],
        ]);
        /** @var list<array{id?: string|null, name: string, kind: string}> $list */
        $list = array_values($data['stages']);
        $pipeline->replaceStages($list, self::userId($request));

        return $this->show($pipeline);
    }

    public function updateReasons(Request $request, Pipeline $pipeline): JsonResponse
    {
        $data = $request->validate([
            'reasons' => ['present', 'array', 'max:'.(int) config('contacts.pipeline.max_lost_reasons', 50)],
            'reasons.*' => ['array:id,label'],
            'reasons.*.id' => ['sometimes', 'nullable', 'uuid', 'distinct'],
            'reasons.*.label' => ['required', 'string', 'min:1', 'max:80'],
        ]);
        /** @var list<array{id?: string|null, label: string}> $list */
        $list = array_values($data['reasons']);
        $pipeline->replaceReasons($list, self::userId($request));

        return $this->show($pipeline);
    }

    /** Won and lost deals closed between two days (default the last 30), lost ones by reason. */
    public function report(Request $request, Pipeline $pipeline): JsonResponse
    {
        $data = $request->validate(['from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $to = isset($data['to']) ? Carbon::parse($data['to'])->addDay()->startOfDay() : now()->addDay()->startOfDay();
        $from = isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(30);
        if ($from->diffInDays($to) > 366) {
            throw Problem::invalid(['from' => ['A report covers at most a year.']]);
        }

        return response()->json(['data' => $pipeline->report($from, $to)]);
    }

    /**
     * Deals, newest in their stage first. Filters: `stage` (a board column), `status`, `owner` (`me` or an id),
     * `contact_id`, `conversation_id`.
     */
    public function index(Request $request, CrmPresenter $presenter): JsonResponse
    {
        $data = $request->validate([
            'stage' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::in(['open', 'won', 'lost'])],
            'owner' => ['sometimes', 'string'],
            'contact_id' => ['sometimes', 'uuid'],
            'conversation_id' => ['sometimes', 'uuid'],
        ]);
        $owner = $data['owner'] ?? null;
        if ($owner !== null && $owner !== 'me' && ! Str::isUuid($owner)) {
            throw Problem::invalid(['owner' => ['me or a team member\'s id.']]);
        }
        $page = Deal::query()
            ->when(isset($data['stage']), fn ($q) => $q->where('stage_id', $data['stage']))
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when($owner !== null, fn ($q) => $q->where('owner_id', $owner === 'me' ? self::userId($request) : $owner))
            ->when(isset($data['contact_id']), fn ($q) => $q->where('contact_id', $data['contact_id']))
            ->when(isset($data['conversation_id']), fn ($q) => $q->where('conversation_id', $data['conversation_id']))
            ->orderByDesc('stage_entered_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['stage_entered_at' => 'datetime', 'id' => 'uuid']));
        $customers = $presenter->customers(array_values(array_map(fn (Deal $d): string => $d->contact_id, $page->items())));

        return CursorPage::response($page, fn (Deal $d): array => CrmPresenter::deal($d, $customers));
    }

    public function store(Request $request, Pipeline $pipeline, CrmPresenter $presenter): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['required', 'uuid'],
            'stage_id' => ['sometimes', 'nullable', 'uuid'],
            ...self::dealRules('required'),
        ]);
        /** @var array{contact_id: string, title: string, value?: int, stage_id?: string|null, owner_id?: string|null, conversation_id?: string|null, order_id?: string|null, expected_close_on?: string|null} $data */
        $deal = $pipeline->create($data, self::userId($request));

        return response()->json(['data' => CrmPresenter::deal($deal, $presenter->customers([$deal->contact_id]))], 201);
    }

    public function showDeal(string $deal, CrmPresenter $presenter): JsonResponse
    {
        $model = self::deal($deal);

        return response()->json(['data' => CrmPresenter::deal($model, $presenter->customers([$model->contact_id]))]);
    }

    public function updateDeal(Request $request, string $deal, Pipeline $pipeline, CrmPresenter $presenter): JsonResponse
    {
        $model = self::deal($deal);
        $data = $request->validate(self::dealRules('sometimes'));
        $model = $pipeline->update($model, $data, self::userId($request));

        return response()->json(['data' => CrmPresenter::deal($model, $presenter->customers([$model->contact_id]))]);
    }

    /** Moves a deal to a stage; a lost stage takes `lost_reason_id` (required when the workspace keeps reasons) and a note. */
    public function move(Request $request, string $deal, Pipeline $pipeline, CrmPresenter $presenter): JsonResponse
    {
        $model = self::deal($deal);
        $data = $request->validate([
            'stage_id' => ['required', 'uuid'],
            'lost_reason_id' => ['sometimes', 'nullable', 'uuid'],
            'lost_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $model = $pipeline->move($model, $data['stage_id'], $data['lost_reason_id'] ?? null, $data['lost_note'] ?? null, self::userId($request));

        return response()->json(['data' => CrmPresenter::deal($model, $presenter->customers([$model->contact_id]))]);
    }

    public function destroyDeal(Request $request, string $deal, Pipeline $pipeline): Response
    {
        $pipeline->delete(self::deal($deal), self::userId($request));

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private static function dealRules(string $required): array
    {
        return [
            'title' => [$required, 'string', 'min:1', 'max:160'],
            'value' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
            'owner_id' => ['sometimes', 'nullable', 'uuid'],
            'conversation_id' => ['sometimes', 'nullable', 'uuid'],
            'order_id' => ['sometimes', 'nullable', 'uuid'],
            'expected_close_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    private static function deal(string $id): Deal
    {
        return (Str::isUuid($id) ? Deal::query()->find($id) : null) ?? throw Problem::notFound('deal-not-found', 'No such deal in this workspace.');
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
