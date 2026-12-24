<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Support\Identity\UserLookup;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Application\CampaignDirectory;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\Tasks;
use Modules\Inbox\Application\ConversationReader;
use Modules\Notifications\Infrastructure\Models\Notification;
use Modules\Orders\Application\OrderReader;

/**
 * A person's feed (W64): their notifications in the active workspace, the unread counts, and marking them read. Names
 * (who did it, the customer, the order number, the campaign) are looked up for the whole page at once when it is read,
 * never stored; something deleted since, or that the person may no longer see (their role changed: TARGET_PERMISSIONS),
 * shows without its name. `target` is where the item leads (the client builds
 * the route): a conversation, an order, a campaign, a template or a task.
 */
final class NotificationFeed
{
    /** What it takes to see a target's names, as on its own screen. */
    public const array TARGET_PERMISSIONS = [
        'conversation' => 'inbox.conversations.view',
        'order' => 'orders.orders.view',
        'campaign' => 'campaigns.campaigns.view',
        'template' => 'whatsapp.templates.view',
        'task' => 'contacts.tasks.view',
    ];

    public function __construct(
        private readonly UserLookup $users,
        private readonly ConversationReader $conversations,
        private readonly ContactDirectory $contacts,
        private readonly OrderReader $orders,
        private readonly CampaignDirectory $campaigns,
        private readonly Tasks $tasks,
    ) {}

    /** @return array{unread: int, by_kind: array<string, int>} on notifications_items_unread_idx */
    public function unread(string $userId): array
    {
        $byKind = ['mention' => 0, 'assignment' => 0, 'order' => 0, 'system' => 0];
        foreach (DB::select('select kind, count(*) as n from notifications_items where user_id = ? and read_at is null group by kind', [$userId]) as $r) {
            $byKind[(string) $r->kind] = (int) $r->n;
        }

        return ['unread' => array_sum($byKind), 'by_kind' => $byKind];
    }

    /**
     * Marks the person's own notifications read: these ids (others' are ignored), or all of them.
     *
     * @param  list<string>|null  $ids  null = all
     */
    public function markRead(string $userId, ?array $ids): int
    {
        return Notification::query()->where('user_id', $userId)->whereNull('read_at')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids ?? []))
            ->update(['read_at' => now()]);
    }

    /**
     * @param  list<Notification>  $items
     * @param  callable(string): bool  $allows  the reader's permission check in this workspace, today
     * @return array<string, array<string, mixed>> id => the item as the API shows it
     */
    public function present(array $items, callable $allows): array
    {
        $byType = ['conversation' => [], 'order' => [], 'campaign' => [], 'template' => [], 'task' => []];
        $actors = [];
        $visible = array_map($allows, self::TARGET_PERMISSIONS);
        foreach ($items as $n) {
            if ($n->target_type !== null && $n->target_id !== null && $visible[$n->target_type]) {
                $byType[$n->target_type][] = $n->target_id;
            }
            if ($n->actor_id !== null) {
                $actors[] = $n->actor_id;
            }
        }
        $people = $this->users->find(array_values(array_unique($actors)));
        $contactOf = $this->conversations->contactsOf($byType['conversation']);
        $names = $this->contacts->find(array_values(array_unique($contactOf)));
        $orders = $this->orders->many($byType['order']);
        $campaigns = $this->campaigns->names($byType['campaign']);
        $tasks = $this->tasks->titles($byType['task']);

        $out = [];
        foreach ($items as $n) {
            $subject = match ($n->target_type) {
                'conversation' => isset($contactOf[(string) $n->target_id]) ? ['customer_name' => $names[$contactOf[(string) $n->target_id]]['name'] ?? null] : [],
                'order' => isset($orders[(string) $n->target_id]) ? ['order_number' => $orders[(string) $n->target_id]->number, 'customer_name' => $orders[(string) $n->target_id]->customerName] : [],
                'campaign' => isset($campaigns[(string) $n->target_id]) ? ['campaign_name' => $campaigns[(string) $n->target_id]['name']] : [],
                'task' => isset($tasks[(string) $n->target_id]) ? ['task_title' => $tasks[(string) $n->target_id]] : [],
                default => [],
            };
            $out[$n->id] = [
                'id' => $n->id,
                'kind' => $n->kind,
                'event' => $n->event,
                'target' => $n->target_type === null ? null : ['type' => $n->target_type, 'id' => $n->target_id],
                'actor' => $n->actor_id === null ? null : ['id' => $n->actor_id, 'name' => $people[$n->actor_id]['name'] ?? null],
                'data' => (object) [...$n->data, ...$subject],
                'read' => $n->read_at !== null,
                'read_at' => $n->read_at?->toIso8601String(),
                'created_at' => $n->created_at->toIso8601String(),
            ];
        }

        return $out;
    }

    /** Deletes notifications older than `notifications.keep_days` (30) on one shard's owner connection, in batches. */
    public static function prune(Connection $db, int $keepDays): int
    {
        $deleted = 0;
        $before = now()->subDays(max(1, $keepDays));
        do {
            $n = $db->delete('delete from notifications_items where id in (select id from notifications_items where created_at < ? limit 5000)', [$before]);
            $deleted += $n;
        } while ($n === 5000);

        return $deleted;
    }
}
