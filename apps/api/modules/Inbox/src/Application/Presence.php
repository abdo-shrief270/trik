<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Who has a conversation open, and who is typing (#63): a short-lived heartbeat per person in Redis (the cache
 * instance: losing it costs nothing), one sorted set per conversation scored by expiry. Clients beat every 10 seconds;
 * an entry lives 20. When the list changes, the team gets `presence.updated` on the inbox channel. Best effort: with
 * Redis down the list is empty and nothing fails.
 */
final class Presence
{
    public const int TTL_SECONDS = 20;

    public const array STATES = ['viewing', 'typing'];

    public function __construct(private readonly Realtime $realtime) {}

    /** @return list<array{user_id: string, state: string, expires_at: string}> */
    public function beat(string $workspaceId, string $conversationId, string $userId, string $state): array
    {
        $now = now()->getTimestamp();
        $key = self::key($workspaceId, $conversationId);

        try {
            $redis = Redis::connection('cache');
            $before = $this->read($redis, $key, $now);
            $redis->zrem($key, $userId.'|viewing', $userId.'|typing');
            if (in_array($state, self::STATES, true)) {
                $redis->zadd($key, $now + self::TTL_SECONDS, $userId.'|'.$state);
            }
            $redis->expire($key, self::TTL_SECONDS * 3);
            $after = $this->read($redis, $key, $now);
        } catch (Throwable $e) {
            Log::warning('Inbox presence unavailable', ['error' => $e->getMessage()]);

            return [];
        }

        if (self::shape($before) !== self::shape($after)) {
            $this->realtime->publish([['channel' => Channels::inbox($workspaceId), 'data' => [
                'type' => 'presence.updated',
                'conversation_id' => $conversationId,
                'viewers' => $after,
            ]]]);
        }

        return $after;
    }

    /** @return list<array{user_id: string, state: string, expires_at: string}> */
    public function current(string $workspaceId, string $conversationId): array
    {
        try {
            return $this->read(Redis::connection('cache'), self::key($workspaceId, $conversationId), now()->getTimestamp());
        } catch (Throwable $e) {
            Log::warning('Inbox presence unavailable', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /** @return list<array{user_id: string, state: string, expires_at: string}> */
    private function read(mixed $redis, string $key, int $now): array
    {
        $redis->zremrangebyscore($key, '-inf', (string) $now);
        /** @var array<string, float|string> $rows */
        $rows = $redis->zrangebyscore($key, (string) ($now + 1), '+inf', ['withscores' => true]);
        $out = [];
        foreach ($rows as $member => $score) {
            [$user, $state] = array_pad(explode('|', (string) $member, 2), 2, '');
            if ($user === '' || ! in_array($state, self::STATES, true)) {
                continue;
            }
            $out[] = ['user_id' => $user, 'state' => $state, 'expires_at' => date(DATE_ATOM, (int) $score)];
        }
        usort($out, fn (array $a, array $b): int => strcmp($a['user_id'], $b['user_id']));

        return $out;
    }

    /**
     * Who and in which state, without the expiry (a heartbeat alone changes nothing for the others).
     *
     * @param  list<array{user_id: string, state: string, expires_at: string}>  $list
     */
    private static function shape(array $list): string
    {
        return implode(',', array_map(fn (array $p): string => $p['user_id'].'|'.$p['state'], $list));
    }

    private static function key(string $workspaceId, string $conversationId): string
    {
        return 'inbox:presence:'.$workspaceId.':'.$conversationId;
    }
}
