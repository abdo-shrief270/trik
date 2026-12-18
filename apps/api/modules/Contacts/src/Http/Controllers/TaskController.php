<?php

declare(strict_types=1);

namespace Modules\Contacts\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Http\QueryFlag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Contacts\Application\CrmPresenter;
use Modules\Contacts\Application\Tasks;
use Modules\Contacts\Infrastructure\Models\Task;

/**
 * Tasks and follow-ups (#272). The list: open tasks oldest due first (overdue on top), done and cancelled ones newest
 * completed first; `owner` (`me` or an id), `contact_id`, `conversation_id`, `deal_id`, `overdue=1`, and a calendar
 * range (`due_from`, `due_to`). People change their own tasks; others' with `contacts.tasks.assign`, which also gives
 * tasks to someone else.
 */
final class TaskController
{
    public function index(Request $request, CrmPresenter $presenter): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['open', 'done', 'cancelled'])],
            'owner' => ['sometimes', 'string'],
            'contact_id' => ['sometimes', 'uuid'],
            'conversation_id' => ['sometimes', 'uuid'],
            'deal_id' => ['sometimes', 'uuid'],
            'overdue' => QueryFlag::rules(),
            'due_from' => ['sometimes', 'date'],
            'due_to' => ['sometimes', 'date', 'after:due_from'],
        ]);
        $owner = $data['owner'] ?? null;
        if ($owner !== null && $owner !== 'me' && ! Str::isUuid($owner)) {
            throw Problem::invalid(['owner' => ['me or a team member\'s id.']]);
        }
        $status = $data['status'] ?? 'open';
        $open = $status === 'open';
        $page = Task::query()
            ->where('status', $status)
            ->when($owner !== null, fn ($q) => $q->where('owner_id', $owner === 'me' ? self::userId($request) : $owner))
            ->when(isset($data['contact_id']), fn ($q) => $q->where('contact_id', $data['contact_id']))
            ->when(isset($data['conversation_id']), fn ($q) => $q->where('conversation_id', $data['conversation_id']))
            ->when(isset($data['deal_id']), fn ($q) => $q->where('deal_id', $data['deal_id']))
            ->when($request->boolean('overdue'), fn ($q) => $q->where('due_at', '<', now()))
            ->when(isset($data['due_from']), fn ($q) => $q->where('due_at', '>=', Carbon::parse((string) $data['due_from'])))
            ->when(isset($data['due_to']), fn ($q) => $q->where('due_at', '<', Carbon::parse((string) $data['due_to'])))
            ->when($open, fn ($q) => $q->orderBy('due_at')->orderBy('id'), fn ($q) => $q->orderByDesc('due_at')->orderByDesc('id'))
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['due_at' => 'datetime', 'id' => 'uuid']));
        $customers = $presenter->customers(array_values(array_filter(array_map(fn (Task $t): ?string => $t->contact_id, $page->items()))));

        return CursorPage::response($page, fn (Task $t): array => CrmPresenter::task($t, $customers));
    }

    public function store(Request $request, Tasks $tasks, CrmPresenter $presenter): JsonResponse
    {
        $data = self::instants($request->validate(self::rules('required')));
        $me = (string) self::userId($request);
        $data['owner_id'] ??= $me;
        if ($data['owner_id'] !== $me) {
            Gate::authorize('contacts.tasks.assign');
        }
        $task = $tasks->create($data, $me);

        return response()->json(['data' => CrmPresenter::task($task, $presenter->customers(array_filter([$task->contact_id])))], 201);
    }

    public function show(string $task, CrmPresenter $presenter): JsonResponse
    {
        $model = self::find($task);

        return response()->json(['data' => CrmPresenter::task($model, $presenter->customers(array_filter([$model->contact_id])))]);
    }

    /** Edits, and `status` (`done`, `cancelled`, `open` again). */
    public function update(Request $request, string $task, Tasks $tasks, CrmPresenter $presenter): JsonResponse
    {
        $model = self::find($task);
        $data = self::instants($request->validate([...self::rules('sometimes'), 'status' => ['sometimes', Rule::in(['open', 'done', 'cancelled'])]]));
        $me = (string) self::userId($request);
        $canAssign = Gate::allows('contacts.tasks.assign');
        if (! $tasks->mayChange($model, $me, $canAssign) || (isset($data['owner_id']) && $data['owner_id'] !== $me && $data['owner_id'] !== $model->owner_id && ! $canAssign)) {
            throw Problem::forbidden('not-task-owner', 'You can change your own tasks. Changing someone else\'s, or giving one away, needs the "assign tasks" permission.');
        }
        $status = $data['status'] ?? null;
        unset($data['status']);
        if ($data !== []) {
            $model = $tasks->update($model, $data, $me);
        }
        if ($status !== null) {
            $model = $tasks->setStatus($model, $status, $me);
        }

        return response()->json(['data' => CrmPresenter::task($model, $presenter->customers(array_filter([$model->contact_id])))]);
    }

    /**
     * Times as UTC instants (a time with an offset is stored as the instant it names).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function instants(array $data): array
    {
        foreach (['due_at', 'remind_at'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = Carbon::parse($data[$field])->utc();
            }
        }

        return $data;
    }

    /** @return array<string, list<mixed>> */
    private static function rules(string $required): array
    {
        return [
            'title' => [$required, 'string', 'min:1', 'max:200'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'due_at' => [$required, 'date'],
            'remind_at' => ['sometimes', 'nullable', 'date'],
            'owner_id' => ['sometimes', 'uuid'],
            'contact_id' => ['sometimes', 'nullable', 'uuid'],
            'conversation_id' => ['sometimes', 'nullable', 'uuid'],
            'deal_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    private static function find(string $id): Task
    {
        return (Str::isUuid($id) ? Task::query()->find($id) : null) ?? throw Problem::notFound('task-not-found', 'No such task in this workspace.');
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
