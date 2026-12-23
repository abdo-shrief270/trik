<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Support\Features\Features;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Inbox\Application\Channels;
use Modules\Notifications\Domain\NotificationEvent;
use Modules\Notifications\Infrastructure\Models\Notification;
use Modules\Notifications\Infrastructure\Models\Preference;

/**
 * Writes notifications (W64) for other modules' events: one row per person who wants it in the app (their choices,
 * S1), in one insert, in the caller's transaction when there is one (so it commits with the change), and
 * `notification.created` on each person's own channel after commit (best effort, with `sound` when they chose it).
 * The person who did the thing is never told about it. Nothing is written where the `notifications` feature is off.
 * Rows hold ids and non-personal details only.
 */
final class Notifier
{
    public const int MAX_RECIPIENTS = 50;

    public function __construct(private readonly TenantContext $tenant, private readonly Realtime $realtime) {}

    /**
     * Call inside the workspace (TenantContext).
     *
     * @param  list<string>  $userIds
     * @param  array{0: string, 1: string}|null  $target  [type, id]
     * @param  array<string, scalar|null>  $data
     * @return int how many were written
     */
    public function notify(string $event, array $userIds, ?array $target, ?string $actorId, array $data = []): int
    {
        $workspaceId = $this->tenant->require();
        $kind = NotificationEvent::KINDS[$event] ?? null;
        $userIds = array_slice(array_values(array_unique(array_filter($userIds, fn (string $id): bool => Str::isUuid($id) && $id !== $actorId))), 0, self::MAX_RECIPIENTS);
        if ($kind === null || $userIds === [] || ! Features::enabled('notifications', $workspaceId)) {
            return 0;
        }
        $choices = [];
        foreach (Preference::query()->whereIn('user_id', $userIds)->get() as $p) {
            $choices[$p->user_id] = NotificationEvent::resolve($p->settings)[$event];
        }
        $rows = [];
        $messages = [];
        $now = now();
        foreach ($userIds as $userId) {
            $mine = $choices[$userId] ?? NotificationEvent::defaults($event);
            if (! $mine['in_app']) {
                continue;
            }
            $id = (string) Str::uuid7();
            $rows[] = [
                'id' => $id, 'workspace_id' => $workspaceId, 'user_id' => $userId, 'kind' => $kind, 'event' => $event,
                'target_type' => $target[0] ?? null, 'target_id' => $target[1] ?? null, 'actor_id' => $actorId,
                'data' => json_encode((object) $data, JSON_THROW_ON_ERROR), 'created_at' => $now,
            ];
            $messages[] = ['channel' => Channels::user($userId), 'data' => [
                'type' => 'notification.created', 'workspace_id' => $workspaceId, 'id' => $id, 'kind' => $kind, 'event' => $event,
                'target' => $target === null ? null : ['type' => $target[0], 'id' => $target[1]], 'sound' => $mine['sound'],
            ]];
        }
        if ($rows === []) {
            return 0;
        }
        Notification::query()->insert($rows);
        DB::afterCommit(fn () => $this->realtime->publish($messages));

        return count($rows);
    }
}
