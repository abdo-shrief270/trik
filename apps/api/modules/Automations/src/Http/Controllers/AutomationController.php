<?php

declare(strict_types=1);

namespace Modules\Automations\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Automations\Application\AutomationPresenter;
use Modules\Automations\Application\Automations;
use Modules\Automations\Application\AutomationSummary;
use Modules\Automations\Application\DryRun;
use Modules\Automations\Application\FlowStats;
use Modules\Automations\Domain\RecipeLibrary;
use Modules\Automations\Domain\RunStatus;
use Modules\Automations\Infrastructure\Models\Automation;
use Modules\Automations\Infrastructure\Models\AutomationVersion;
use Modules\Automations\Infrastructure\Models\Run;
use Modules\Automations\Infrastructure\Models\RunStep;
use Modules\Orders\Application\OrderReader;

/** Automations (WP21): CRUD, publish, pause, versions, the recipe library, test runs, run history and flow analytics. */
final class AutomationController
{
    public function index(Request $request, AutomationPresenter $presenter): JsonResponse
    {
        $request->validate(['status' => ['sometimes', Rule::in(['draft', 'active', 'paused', 'archived'])], 'sort' => ['sometimes', Rule::in(['newest', 'priority'])]]);
        // `priority` (W41): the order keyword rules answer in (lower first), then newest
        $byPriority = $request->string('sort')->toString() === 'priority';
        $page = Automation::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()),
                fn ($q) => $q->where('status', '<>', 'archived'))
            ->when($byPriority, fn ($q) => $q->orderBy('priority'))
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, $byPriority ? ['priority' => 'int', 'id' => 'uuid'] : ['id' => 'uuid']));
        $presented = [];
        foreach ($presenter->many(array_values($page->items())) as $item) {
            $presented[(string) $item['id']] = $item;
        }

        return CursorPage::response($page, fn (Automation $a): array => $presented[$a->id]);
    }

    public function store(Request $request, Automations $automations, AutomationPresenter $presenter): JsonResponse
    {
        /** @var array{name: string, description?: string|null, priority?: int, definition?: array<string, mixed>} $data */
        $data = $request->validate(self::rules('required'));

        return response()->json(['data' => $presenter->one($automations->create($data, self::userId($request)))], 201);
    }

    public function show(string $automation, AutomationPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one(self::find($automation))]);
    }

    public function update(Request $request, string $automation, Automations $automations, AutomationPresenter $presenter): JsonResponse
    {
        /** @var array{name?: string, description?: string|null, priority?: int, definition?: array<string, mixed>} $data */
        $data = $request->validate(self::rules('sometimes'));

        return response()->json(['data' => $presenter->one($automations->update(self::find($automation), $data, self::userId($request), self::expected($request)))]);
    }

    public function destroy(Request $request, string $automation, Automations $automations, AutomationPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one($automations->archive(self::find($automation), self::userId($request)))]);
    }

    public function publish(Request $request, string $automation, Automations $automations, AutomationPresenter $presenter): JsonResponse
    {
        $model = self::find($automation);
        $version = $automations->publish($model, self::userId($request), expected: self::expected($request));

        return response()->json(['data' => [...$presenter->one($model), 'version' => $presenter->version($version, false)]]);
    }

    public function pause(Request $request, string $automation, Automations $automations, AutomationPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one($automations->pause(self::find($automation), self::userId($request)))]);
    }

    public function resume(Request $request, string $automation, Automations $automations, AutomationPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one($automations->resume(self::find($automation), self::userId($request)))]);
    }

    public function versions(string $automation, AutomationPresenter $presenter): JsonResponse
    {
        $model = self::find($automation);
        $versions = AutomationVersion::query()->where('automation_id', $model->id)->orderByDesc('version')->limit(100)->get();

        return response()->json(['data' => array_values($versions->map(fn (AutomationVersion $v): array => $presenter->version($v))->all())]);
    }

    public function restore(Request $request, string $automation, int $version, Automations $automations, AutomationPresenter $presenter): JsonResponse
    {
        $model = self::find($automation);
        $published = $automations->restore($model, $version, self::userId($request), self::expected($request));

        return response()->json(['data' => [...$presenter->one($model->refresh()), 'version' => $presenter->version($published, false)]]);
    }

    public function test(Request $request, string $automation, DryRun $dryRun, OrderReader $orders): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['required', 'uuid'],
            'order_id' => ['sometimes', 'nullable', 'uuid'],
            'cart_id' => ['sometimes', 'nullable', 'uuid'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:100'],
            'source' => ['sometimes', Rule::in(['draft', 'published'])],
        ]);
        $model = self::find($automation);
        $definition = $model->draft;
        if (($data['source'] ?? 'draft') === 'published') {
            $published = $model->published_version_id === null ? null : AutomationVersion::query()->find($model->published_version_id);
            if ($published === null) {
                throw Problem::conflict('not-published', 'This automation has no published version yet.');
            }
            $definition = $published->definition;
        }
        if (isset($data['order_id']) && $orders->find((string) $data['order_id']) === null) {
            throw Problem::invalid(['order_id' => ['No such order in this workspace.']]);
        }
        $context = array_filter(['order_id' => $data['order_id'] ?? null, 'cart_id' => $data['cart_id'] ?? null, 'keyword' => $data['keyword'] ?? null]);

        return response()->json(['data' => $dryRun->run($definition, (string) $data['contact_id'], $context)]);
    }

    public function runs(Request $request, string $automation, AutomationPresenter $presenter): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', Rule::enum(RunStatus::class)],
            'contact_id' => ['sometimes', 'uuid'],
        ]);
        $model = self::find($automation);
        $page = Run::query()->where('workspace_id', $model->workspace_id)->where('automation_id', $model->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('contact_id'), fn ($q) => $q->where('contact_id', $request->string('contact_id')->toString()))
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));
        $presented = [];
        foreach ($presenter->runs(array_values($page->items())) as $item) {
            $presented[(string) $item['id']] = $item;
        }

        return CursorPage::response($page, fn (Run $r): array => $presented[$r->id]);
    }

    public function run(string $automation, string $run, AutomationPresenter $presenter): JsonResponse
    {
        $model = self::find($automation);
        /** @var Run $found */
        $found = Run::query()->where('automation_id', $model->id)->findOrFail($run);
        $steps = RunStep::query()->where('run_id', $found->id)->orderBy('created_at')->orderBy('id')->limit(200)->get();

        return response()->json(['data' => [...$presenter->runs([$found])[0], ...$presenter->steps(array_values($steps->all()))]]);
    }

    public function stats(string $automation, FlowStats $stats): JsonResponse
    {
        return response()->json(['data' => $stats->forAutomation(self::find($automation)->id)]);
    }

    /**
     * Every automation's numbers over the last `days` days (default 30) in one call, for the list (W41): runs started
     * (completed, failed), messages sent and their estimated cost. Automations with nothing in the window are absent.
     */
    public function summary(Request $request, AutomationSummary $summary, TenantContext $tenant): JsonResponse
    {
        $days = (int) ($request->validate(['days' => ['sometimes', 'integer', 'between:1,'.AutomationSummary::MAX_DAYS]])['days'] ?? 30);
        $rows = [];
        foreach ($summary->recent($tenant->require(), $days) as $id => $n) {
            $rows[] = ['automation_id' => $id, ...$n, 'cost_egp' => AutomationSummary::egp($n['cost_micros'])];
        }

        return response()->json(['data' => $rows, 'meta' => ['days' => $days, 'since' => now()->subDays($days)->toIso8601String()]]);
    }

    public function recipes(): JsonResponse
    {
        return response()->json(['data' => RecipeLibrary::all()]);
    }

    public function install(Request $request, string $key, Automations $automations, AutomationPresenter $presenter): JsonResponse
    {
        $data = $request->validate(['language' => ['sometimes', Rule::in(['ar', 'en'])]]);

        return response()->json(['data' => $presenter->one($automations->installRecipe($key, (string) ($data['language'] ?? 'ar'), self::userId($request)))], 201);
    }

    /** @return array<string, list<mixed>> */
    private static function rules(string $presence): array
    {
        return [
            'name' => [$presence, 'string', 'min:1', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'priority' => ['sometimes', 'integer', 'between:0,1000'],
            'definition' => ['sometimes', 'array'],
        ];
    }

    private static function find(string $id): Automation
    {
        /** @var Automation */
        return Automation::query()->findOrFail($id);
    }

    /** The `revision` the person was looking at, when the client sends it. */
    private static function expected(Request $request): ?string
    {
        $data = $request->validate(['expected_revision' => ['sometimes', 'string', 'max:64']]);

        return isset($data['expected_revision']) ? (string) $data['expected_revision'] : null;
    }

    private static function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
