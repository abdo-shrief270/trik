<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\Events\TaskReminded;
use Modules\Contacts\Application\Jobs\SendTaskReminders;
use Modules\Inbox\Application\Channels;
use stdClass;

/**
 * Task reminders (#272): `contacts:tick` finds due reminders on each shard's owner connection (ids only, the partial
 * index `contacts_tasks_remind_idx`) and queues one SendTaskReminders job per workspace (inside it: QueueTenancy). The
 * job claims them (`reminded_at`, once: a retried job or a second tick finds nothing) and sends `task.reminder` to each
 * owner's channel, and TaskReminded for their notification, after the commit. Only workspaces with the `crm` feature.
 */
final class TaskReminders
{
    public function __construct(private readonly TenantContext $tenant, private readonly Realtime $realtime, private readonly TeamMembers $members) {}

    /** @return array<string, list<string>> workspace id => due task ids */
    public function due(ConnectionInterface $owner, int $limit): array
    {
        $out = [];
        foreach ($owner->select(
            "select id, workspace_id from contacts_tasks where status = 'open' and reminded_at is null and remind_at <= ? order by remind_at limit ?",
            [now()->format('Y-m-d H:i:s.uP'), $limit],
        ) as $row) {
            $out[(string) $row->workspace_id][] = (string) $row->id;
        }

        return $out;
    }

    /** @param list<string> $ids */
    public function queue(string $workspaceId, array $ids): void
    {
        $this->tenant->run($workspaceId, function () use ($ids): void {
            SendTaskReminders::dispatch($ids); // a statement: the job is queued while the workspace is active
        });
    }

    /**
     * Claims and sends the reminders of these tasks (still open, not reminded yet, due).
     *
     * @param  list<string>  $ids
     */
    public function send(array $ids): int
    {
        return DB::transaction(function () use ($ids): int {
            $rows = DB::select(
                "update contacts_tasks set reminded_at = now() where workspace_id = ?::uuid and id = any(?::uuid[]) and status = 'open' and reminded_at is null"
                .' and remind_at <= now() returning id, owner_id, title, due_at, contact_id, conversation_id',
                [$this->tenant->require(), '{'.implode(',', $ids).'}'],
            );
            $workspace = $this->tenant->require();
            // an owner who left the team (or can no longer see customers) isn't told about the workspace's customers
            $owners = [];
            foreach (array_unique(array_map(fn (stdClass $r): string => (string) $r->owner_id, $rows)) as $owner) {
                $owners[$owner] = $this->members->mayOwn($owner);
            }
            $rows = array_filter($rows, fn (stdClass $r): bool => $owners[(string) $r->owner_id]);
            $events = array_map(fn (stdClass $r): array => ['channel' => Channels::user((string) $r->owner_id), 'data' => [
                'type' => 'task.reminder',
                'workspace_id' => $workspace,
                'task_id' => (string) $r->id,
                'title' => (string) $r->title,
                'due_at' => Carbon::parse((string) $r->due_at)->utc()->toIso8601String(),
                'contact_id' => $r->contact_id === null ? null : (string) $r->contact_id,
                'conversation_id' => $r->conversation_id === null ? null : (string) $r->conversation_id,
            ]], array_values($rows));
            DB::afterCommit(fn () => $events === [] ? null : $this->realtime->publish($events));
            foreach ($rows as $r) {
                $told = new TaskReminded($workspace, (string) $r->id, (string) $r->owner_id);
                DB::afterCommit(fn () => event($told)); // the owner's notification
            }

            return count($rows);
        });
    }
}
