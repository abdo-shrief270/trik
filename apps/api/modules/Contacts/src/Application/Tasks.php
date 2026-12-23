<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Contacts\Infrastructure\Models\Deal;
use Modules\Contacts\Infrastructure\Models\Task;
use Modules\Inbox\Application\ConversationReader;

/**
 * Tasks and follow-ups (#272): something to do by a time, with an owner (a team member who can see customers), about a
 * customer, their conversation or a deal. Open tasks list oldest due first, so overdue ones are on top. A reminder
 * (`remind_at`, default the due time) is sent once by `contacts:tick` (TaskReminders): `task.reminder` on the owner's
 * channel. Done and cancelled tasks stay for the record.
 */
final class Tasks
{
    public function __construct(
        private readonly TeamMembers $members,
        private readonly ConversationReader $conversations,
        private readonly ContactActivity $activity,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated
     */
    public function create(array $data, string $actorId): Task
    {
        $data = $this->links($data);
        $this->members->assertOwner((string) $data['owner_id']);

        return DB::transaction(function () use ($data, $actorId): Task {
            $task = Task::query()->create([
                'title' => trim((string) $data['title']),
                'notes' => self::text($data['notes'] ?? null),
                'due_at' => $data['due_at'],
                'remind_at' => $data['remind_at'] ?? $data['due_at'],
                'owner_id' => $data['owner_id'],
                'contact_id' => $data['contact_id'] ?? null,
                'conversation_id' => $data['conversation_id'] ?? null,
                'deal_id' => $data['deal_id'] ?? null,
                'status' => 'open',
                'created_by' => $actorId,
            ]);
            if ($task->contact_id !== null) {
                $this->activity->record($task->contact_id, 'task_created', $actorId, ['task_id' => $task->id, 'due_at' => $task->due_at->toIso8601String()]);
            }

            return $task;
        });
    }

    /**
     * Title, notes, due and reminder times, owner and links. A new due or reminder time sends the reminder again.
     *
     * @param  array<string, mixed>  $data  validated
     */
    public function update(Task $task, array $data, string $actorId): Task
    {
        $data = $this->links($data, $task);
        if (isset($data['owner_id']) && $data['owner_id'] !== $task->owner_id) {
            $this->members->assertOwner((string) $data['owner_id']);
        }

        return DB::transaction(function () use ($task, $data): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            foreach (['title', 'notes', 'due_at', 'remind_at', 'owner_id', 'contact_id', 'conversation_id', 'deal_id'] as $field) {
                if (array_key_exists($field, $data)) {
                    $task->setAttribute($field, in_array($field, ['title', 'notes'], true) ? self::text($data[$field]) : $data[$field]);
                }
            }
            if ($task->isDirty('due_at') && ! array_key_exists('remind_at', $data)) {
                $task->remind_at = $task->due_at;
            }
            if ($task->isDirty(['due_at', 'remind_at'])) {
                $task->reminded_at = null;
            }
            $task->save();

            return $task;
        });
    }

    /** Done (`done`), cancelled (`cancelled`) or open again (`open`). */
    public function setStatus(Task $task, string $status, string $actorId): Task
    {
        return DB::transaction(function () use ($task, $status, $actorId): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            if ($task->status === $status) {
                return $task;
            }
            $task->forceFill([
                'status' => $status,
                'completed_at' => $status === 'open' ? null : now(),
                'completed_by' => $status === 'open' ? null : $actorId,
            ])->save();
            if ($task->contact_id !== null && $status === 'done') {
                $this->activity->record($task->contact_id, 'task_done', $actorId, ['task_id' => $task->id]);
            }

            return $task;
        });
    }

    /**
     * The titles of these tasks of the active workspace (a notification names the task when it is read).
     *
     * @param  list<string>  $ids
     * @return array<string, string> id => title
     */
    public function titles(array $ids): array
    {
        $out = [];
        foreach ($ids === [] ? [] : Task::query()->whereIn('id', $ids)->get(['id', 'title']) as $task) {
            $out[$task->id] = $task->title;
        }

        return $out;
    }

    /** May this person change this task? Their own, or anyone's with `contacts.tasks.assign`. */
    public function mayChange(Task $task, string $userId, bool $canAssign): bool
    {
        return $canAssign || $task->owner_id === $userId || $task->created_by === $userId;
    }

    /**
     * The links must be this workspace's and agree: a conversation or a deal fills in its customer; a customer given
     * with them must be the same one.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function links(array $data, ?Task $task = null): array
    {
        $contact = array_key_exists('contact_id', $data) ? $data['contact_id'] : $task?->contact_id;
        if (isset($data['conversation_id'])) {
            $of = $this->conversations->contactOf((string) $data['conversation_id']) ?? throw Problem::invalid(['conversation_id' => ['Not a conversation of this workspace.']]);
            if ($contact !== null && $contact !== $of) {
                throw Problem::invalid(['conversation_id' => ['Not this customer\'s conversation.']]);
            }
            $contact = $of;
        }
        if (isset($data['deal_id'])) {
            $deal = Deal::query()->whereKey($data['deal_id'])->first() ?? throw Problem::invalid(['deal_id' => ['Not a deal of this workspace.']]);
            if ($contact !== null && $contact !== $deal->contact_id) {
                throw Problem::invalid(['deal_id' => ['Not this customer\'s deal.']]);
            }
            $contact = $deal->contact_id;
        }
        if (isset($data['contact_id']) && ! Contact::query()->whereKey($data['contact_id'])->exists()) {
            throw Problem::invalid(['contact_id' => ['Not a customer of this workspace.']]);
        }
        if ($contact !== null && ($task === null || $contact !== $task->contact_id)) {
            $data['contact_id'] = $contact;
        }

        return $data;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
