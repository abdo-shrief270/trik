<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\QueryFlag;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Inbox\Application\Channels;
use Modules\Notifications\Application\NotificationFeed;
use Modules\Notifications\Application\NotificationPreferences;
use Modules\Notifications\Domain\NotificationEvent;
use Modules\Notifications\Infrastructure\Models\Notification;

/**
 * Your own notifications in this workspace (W64) and your choices (S1). Any member: each person only ever reads and
 * changes their own (every query is on their user id, inside the workspace's row-level security).
 */
final class NotificationController
{
    /** Newest first, cursor pages; `kind` (mention, assignment, order, system) and `unread=1` filter. */
    public function index(Request $request, NotificationFeed $feed): JsonResponse
    {
        $request->validate(['kind' => ['sometimes', Rule::in(NotificationEvent::FEED_KINDS)], 'unread' => QueryFlag::rules()]);
        $page = Notification::query()->where('user_id', self::userId($request))
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')->toString()))
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));
        $shown = $feed->present(array_values($page->items()), fn (string $permission): bool => Gate::allows($permission));

        return CursorPage::response($page, fn (Notification $n): array => $shown[$n->id]);
    }

    public function unreadCount(Request $request, NotificationFeed $feed): JsonResponse
    {
        return response()->json(['data' => $feed->unread(self::userId($request))]);
    }

    /** `ids` (up to 100 of your own) or `all: true`. Your other devices hear `notification.read`. */
    public function read(Request $request, NotificationFeed $feed, Realtime $realtime, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required_without:all', 'array', 'min:1', 'max:100'],
            'ids.*' => ['uuid'],
            'all' => ['sometimes', 'accepted'],
        ]);
        $userId = self::userId($request);
        /** @var list<string>|null $ids */
        $ids = isset($data['ids']) ? array_values(array_map('strtolower', $data['ids'])) : null;
        $marked = $feed->markRead($userId, $ids);
        if ($marked > 0) {
            $realtime->publish([['channel' => Channels::user($userId), 'data' => ['type' => 'notification.read', 'workspace_id' => $tenant->require(), 'ids' => $ids, 'all' => $ids === null]]]);
        }

        return response()->json(['data' => ['marked' => $marked, ...$feed->unread($userId)]]);
    }

    public function preferences(Request $request, NotificationPreferences $preferences): JsonResponse
    {
        return response()->json(['data' => self::presentPreferences($preferences->of(self::userId($request)))]);
    }

    /** `events`: event => channel => on/off, only what changes. */
    public function updatePreferences(Request $request, NotificationPreferences $preferences): JsonResponse
    {
        $rules = ['events' => ['required', 'array:'.implode(',', array_keys(NotificationEvent::KINDS))]];
        foreach (array_keys(NotificationEvent::KINDS) as $event) {
            $rules["events.{$event}"] = ['sometimes', 'array:'.implode(',', NotificationEvent::CHANNELS)];
            foreach (NotificationEvent::CHANNELS as $channel) {
                $rules["events.{$event}.{$channel}"] = ['sometimes', 'boolean'];
            }
        }
        /** @var array{events: array<string, array<string, bool>>} $data */
        $data = $request->validate($rules);
        $changes = [];
        foreach ($data['events'] as $event => $channels) {
            foreach ($channels as $channel => $on) {
                $changes[$event][$channel] = (bool) $on;
            }
        }

        return response()->json(['data' => self::presentPreferences($preferences->update(self::userId($request), $changes))]);
    }

    /**
     * @param  array<string, array<string, bool>>  $choices
     * @return array<string, mixed>
     */
    private static function presentPreferences(array $choices): array
    {
        $events = [];
        foreach ($choices as $event => $channels) {
            $events[] = ['event' => $event, 'kind' => NotificationEvent::KINDS[$event], ...$channels];
        }

        return ['events' => $events, 'channels' => NotificationEvent::CHANNELS, 'delivered_channels' => NotificationEvent::DELIVERED];
    }

    private static function userId(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();
        abort_unless(is_string($id), 401);

        return $id;
    }
}
