<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use App\Support\Authorization\MemberAccess;
use App\Support\Authorization\PermissionRegistry;

/**
 * Which channels a member's role opens in a workspace: what the token carries (POST /v1/realtime/token), and what they leave
 * when the role changes (Live::accessChanged()).
 *
 * `inbox:{workspace}` carries the events of conversations and of orders together. Somebody whose role sees only one of the two is on
 * `inbox:{workspace}:chats` or `orders:{workspace}` instead, and never hears of the other: copies() puts each event there, too.
 */
final class LiveChannels
{
    private const string CHATS = 'inbox.conversations.view';

    private const string ORDERS = 'orders.orders.view';

    /** The events on `inbox:{workspace}` that tell something about an order. */
    private const array OF_ORDERS = ['order.updated', 'confirmation.escalated', 'change_request.updated', 'call.updated', 'return.updated', 'delivery_rescue.needs_agent', 'review.unhappy'];

    /** Those that tell nothing about a conversation or an order: for both. */
    private const array OF_BOTH = ['agent.status_changed', 'whatsapp.number_alert', 'whatsapp.number_receiving'];

    /** @return list<string> */
    public static function of(string $workspaceId, ?MemberAccess $access): array
    {
        if ($access === null) {
            return [];
        }
        $registry = app(PermissionRegistry::class);
        $can = static fn (string $permission): bool => $registry->allows($access->grants, $permission);

        $channels = [Live::channel($workspaceId)];
        $events = match ([$can(self::CHATS), $can(self::ORDERS)]) {
            [true, true] => 'inbox:'.$workspaceId,
            [true, false] => self::chats($workspaceId),
            [false, true] => self::orders($workspaceId),
            [false, false] => null,
        };
        if ($events !== null) {
            $channels[] = $events;
        }
        foreach ((array) config('live.areas') as $area => $permissions) {
            foreach ((array) $permissions as $permission) {
                if ($can($permission)) {
                    $channels[] = Live::channel($workspaceId, (string) $area);

                    break;
                }
            }
        }

        return $channels;
    }

    /** @return list<string> every channel there is for a workspace */
    public static function all(string $workspaceId): array
    {
        return array_values(array_unique([
            Live::channel($workspaceId), 'inbox:'.$workspaceId, self::chats($workspaceId), self::orders($workspaceId),
            ...array_map(fn (int|string $area): string => Live::channel($workspaceId, (string) $area), array_keys((array) config('live.areas'))),
        ]));
    }

    /**
     * The events of `inbox:{workspace}`, and beside each its copy for those who only see that half. An event nobody named here goes
     * to the half of the conversations, as the channel's name says.
     *
     * @param  list<array{channel: string, data: array<string, mixed>}>  $messages
     * @return list<array{channel: string, data: array<string, mixed>}>
     */
    public static function withCopies(array $messages): array
    {
        $all = [];
        foreach ($messages as $message) {
            $all[] = $message;
            if (preg_match('/^inbox:([^:]+)$/', $message['channel'], $m) !== 1) {
                continue;
            }
            $type = $message['data']['type'] ?? null;
            $both = in_array($type, self::OF_BOTH, true);
            $order = in_array($type, self::OF_ORDERS, true);
            if ($order || $both) {
                $all[] = ['channel' => self::orders($m[1]), 'data' => $message['data']];
            }
            if (! $order || $both) {
                $all[] = ['channel' => self::chats($m[1]), 'data' => $message['data']];
            }
        }

        return $all;
    }

    private static function chats(string $workspaceId): string
    {
        return 'inbox:'.$workspaceId.':chats';
    }

    private static function orders(string $workspaceId): string
    {
        return 'orders:'.$workspaceId;
    }
}
