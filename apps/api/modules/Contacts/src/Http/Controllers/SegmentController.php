<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Contacts\Application\ContactListFilters;
use Modules\Contacts\Application\CrmPresenter;
use Modules\Contacts\Application\Segments;
use Modules\Contacts\Domain\SegmentDefinition;
use Modules\Contacts\Infrastructure\Models\Segment;

/** Dynamic segments (#75, #124): saved filters, a live count, their members, and an unsaved preview. */
final class SegmentController
{
    public function index(): JsonResponse
    {
        $segments = Segment::query()->whereNull('deleted_at')->orderBy('name')->get();

        return response()->json(['data' => $segments->map(fn (Segment $s): array => CrmPresenter::segment($s))->values()->all()]);
    }

    public function store(Request $request, Segments $segments): JsonResponse
    {
        // W10 "save as segment": the customers list's own filters, turned into the same definition server-side
        if (! $request->has('definition') && is_array($request->input('filters'))) {
            $rules = ['filters' => ['array:blocked,tier,flag,tag,consent'], 'filters.blocked' => ['sometimes', 'boolean']];
            foreach (['tier', 'flag', 'tag', 'consent', 'consent.marketing', 'consent.utility'] as $key) {
                $rules['filters.'.$key] = ContactListFilters::rules()[$key];
            }
            /** @var array<string, mixed> $filters */
            $filters = $request->validate($rules)['filters'] ?? [];
            $request->merge(['definition' => SegmentDefinition::fromListFilters($filters)]);
        }
        $data = $request->validate(self::rules(true));
        $this->throttle($request); // saving counts it: the same budget as a preview
        $segment = $segments->create($data, self::userId($request));

        return response()->json(['data' => CrmPresenter::segment($segment, $segments->refreshCount($segment))], 201);
    }

    /** With a live count (stored on the segment for the list). */
    public function show(Request $request, string $segment, Segments $segments): JsonResponse
    {
        $this->throttle($request);
        $model = $segments->find($segment);

        return response()->json(['data' => CrmPresenter::segment($model, $segments->refreshCount($model))]);
    }

    public function update(Request $request, string $segment, Segments $segments): JsonResponse
    {
        $model = $segments->find($segment);
        $data = $request->validate(self::rules(false));
        if (array_key_exists('definition', $data)) {
            $this->throttle($request); // a new definition is counted again
        }
        $model = $segments->update($model, $data, self::userId($request));

        return response()->json(['data' => CrmPresenter::segment($model, $model->last_count === null ? $segments->refreshCount($model) : null)]);
    }

    public function destroy(Request $request, string $segment, Segments $segments): Response
    {
        $segments->delete($segments->find($segment), self::userId($request));

        return response()->noContent();
    }

    /** The count and the first contacts of a definition, before it is saved. */
    public function preview(Request $request, Segments $segments, CrmPresenter $presenter): JsonResponse
    {
        $request->validate(['definition' => ['required', 'array']]);
        $this->throttle($request);
        $definition = $segments->check($request->input('definition'));
        $sample = $segments->page($definition, null, 10);

        return response()->json(['data' => [
            'count' => $segments->count($definition),
            'sample' => array_values($presenter->customers($sample)),
        ]]);
    }

    /** The segment's contacts in id order, `?after=` the last id of the previous page (at most 100 a page). */
    public function members(Request $request, string $segment, Segments $segments, CrmPresenter $presenter): JsonResponse
    {
        $data = $request->validate(['after' => ['sometimes', 'uuid'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $this->throttle($request);
        $limit = (int) ($data['per_page'] ?? 50);
        $ids = $segments->page($segments->find($segment)->definition, $data['after'] ?? null, $limit + 1);
        $more = count($ids) > $limit;
        $ids = array_slice($ids, 0, $limit);
        $customers = $presenter->customers($ids);

        return response()->json([
            'data' => array_values(array_filter(array_map(fn (string $id): ?array => $customers[$id] ?? null, $ids))),
            'meta' => ['next_after' => $more ? end($ids) : null],
        ]);
    }

    /** @return array<string, list<mixed>> */
    private static function rules(bool $create): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:1', 'max:80'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'definition' => [$required, 'array'],
        ];
    }

    /**
     * Counting is the expensive part: `contacts.segments.previews_per_minute` (30) a person a minute, after the
     * workspace check (the controller runs after `workspace`).
     */
    private function throttle(Request $request): void
    {
        $key = 'segment-count:'.app(TenantContext::class)->require().':'.self::userId($request);
        if (! RateLimiter::attempt($key, max(1, (int) config('contacts.segments.previews_per_minute', 30)), fn (): bool => true, 60)) {
            throw Problem::make(429, 'too-many-requests', 'Too many segment counts. Wait a minute and try again.', ['retry_after' => RateLimiter::availableIn($key)]);
        }
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
