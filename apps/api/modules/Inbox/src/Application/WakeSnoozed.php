<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Infrastructure\Models\Conversation;

/**
 * Wakes snoozed conversations whose time came (#67): found across workspaces on a shard's owner connection (ids only,
 * the partial index), then woken inside each workspace. The team gets `conversation.updated`, and whoever snoozed it
 * `conversation.snooze_ended` on their own channel, and every member their new badges (a woken chat counts as unread).
 */
final class WakeSnoozed
{
    public function __construct(private readonly TenantContext $tenant, private readonly Realtime $realtime, private readonly BadgeCounts $badges, private readonly ContactDirectory $contacts) {}

    /** @return array<string, list<string>> workspace id => due conversation ids */
    public function due(ConnectionInterface $owner, int $limit): array
    {
        $out = [];
        foreach ($owner->select(
            'select id, workspace_id from inbox_conversations where snoozed_until is not null and snoozed_until <= ? order by snoozed_until limit ?',
            [now()->format('Y-m-d H:i:s.uP'), $limit],
        ) as $row) {
            $out[(string) $row->workspace_id][] = (string) $row->id;
        }

        return $out;
    }

    /** @param list<string> $ids */
    public function wake(string $workspaceId, array $ids): int
    {
        return $this->tenant->run($workspaceId, fn (): int => DB::transaction(function () use ($ids): int {
            $events = [];
            $rows = Conversation::query()->whereIn('id', $ids)->whereNotNull('snoozed_until')->where('snoozed_until', '<=', now())->lockForUpdate()->get();
            // the customer's name for the toast (#548)
            $names = $rows->isEmpty() ? [] : $this->contacts->find(array_values(array_unique($rows->pluck('contact_id')->filter()->map(fn (mixed $id): string => (string) $id)->values()->all())));
            foreach ($rows as $c) {
                $by = $c->snoozed_by;
                $c->fill(['snoozed_until' => null, 'snoozed_by' => null])->save();
                $events[] = ManageConversation::event($c);
                if ($by !== null) {
                    $events[] = ['channel' => Channels::user($by), 'data' => [
                        'type' => 'conversation.snooze_ended',
                        'workspace_id' => $c->workspace_id,
                        'conversation_id' => $c->id,
                        'customer_name' => $c->contact_id === null ? null : ($names[$c->contact_id]['name'] ?? null),
                    ]];
                }
            }
            DB::afterCommit(function () use ($events): void {
                $this->realtime->publish($events);
                if ($events !== []) {
                    $this->badges->push(); // a woken chat counts as unread again
                }
            });

            return $rows->count();
        }));
    }
}
