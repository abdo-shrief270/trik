<?php

declare(strict_types=1);

namespace Modules\Developer\Application;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Requests per key and month (#286): an atomic Redis counter on every request (the monthly quota reads it), written back
 * to developer_api_usage at most once a minute per key (with "last used"). A counter lost with Redis starts again from
 * the stored count. Months are UTC. Call inside the key's workspace.
 */
final class KeyUsage
{
    /** Counts one request and returns the month's total so far. */
    public function hit(string $keyId): int
    {
        $counter = self::counter($keyId);
        try {
            if (Cache::add($counter, 0, 40 * 86400)) {
                // a fresh counter (new month, or Redis lost it): carry on from what is stored
                $stored = $this->stored($keyId);
                if ($stored > 0) {
                    Cache::increment($counter, $stored);
                }
            }

            return (int) Cache::increment($counter);
        } catch (Throwable $e) {
            report($e);

            return $this->stored($keyId);
        }
    }

    /** The month's count as stored, raised to the live counter (never lowered). */
    public function persist(string $workspaceId, string $keyId, int $count): void
    {
        DB::statement(
            'insert into developer_api_usage (workspace_id, key_id, month, requests, updated_at) values (?, ?, ?, ?, now())
             on conflict (key_id, month) do update set requests = greatest(developer_api_usage.requests, excluded.requests), updated_at = now()',
            [$workspaceId, $keyId, self::monthStart(), $count],
        );
    }

    public function month(string $keyId): int
    {
        try {
            $live = Cache::get(self::counter($keyId));
        } catch (Throwable) {
            $live = null;
        }

        return max(is_numeric($live) ? (int) $live : 0, $this->stored($keyId));
    }

    private function stored(string $keyId): int
    {
        return (int) DB::table('developer_api_usage')->where('key_id', $keyId)->where('month', self::monthStart())->value('requests');
    }

    private static function counter(string $keyId): string
    {
        return 'developer:usage:'.$keyId.':'.now()->utc()->format('Ym');
    }

    private static function monthStart(): string
    {
        return now()->utc()->startOfMonth()->toDateString();
    }
}
