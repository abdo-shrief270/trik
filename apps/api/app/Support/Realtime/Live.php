<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Support\Facades\Cache;
use Throwable;
use WeakMap;

/**
 * "This changed": tells every open screen that something it may show is different now, and nothing more. A message names an
 * area (`{"type": "changed", "area": "features"}`), never what changed or by whom: the screen asks the API again, and the
 * API answers what that person may see. The areas and who hears of them are in `config/live.php`.
 *
 *  - **After the commit**, once per area whatever the number of calls in the transaction. Nothing after a rollback.
 *  - **A burst is two messages** per channel and area in WINDOW_SECONDS, however many workers write: the first change is
 *    told at once, the second says `again` (look once more when the window is over), and every other one is covered by
 *    that look. So an import of 10,000 orders is one message a second, and the last change is never missed.
 *  - **Best effort**, like all of Realtime: a message that is lost is made up for when the app connects again.
 *
 * Every signed-in person is on EVERYONE (announcements, maintenance, features for all), every member on their workspace's channel.
 */
final class Live
{
    public const string EVERYONE = 'workspace:everyone';

    public const int WINDOW_SECONDS = 2;

    /** Everyone's screens don't ask in the same instant: they wait up to this long, each its own time. */
    public const int SPREAD_MS = 1500;

    private const int REMEMBERED = 500;

    /** @var WeakMap<DatabaseTransactionRecord, array<string, array{0: string, 1: array<string, mixed>}>> told when this transaction commits */
    private WeakMap $waiting;

    /** @var array<string, float> channel and area => until then this process has nothing to add (hrtime, seconds) */
    private array $covered = [];

    public function __construct()
    {
        $this->waiting = new WeakMap;
    }

    /** The channel of a workspace's members, or of those who may see one area (config/live.php). */
    public static function channel(string $workspaceId, ?string $area = null): string
    {
        return 'workspace:'.$workspaceId.($area === null || config("live.areas.{$area}") === null ? '' : ':'.$area);
    }

    /** Something in this area of the workspace changed. */
    public static function changed(string $workspaceId, string $area): void
    {
        self::tell(self::channel($workspaceId, $area), ['area' => $area]);
    }

    /** Something changed for every workspace. */
    public static function everyone(string $area): void
    {
        self::tell(self::EVERYONE, ['area' => $area, 'spread' => self::SPREAD_MS]);
    }

    /** Something changed for this person, in whichever workspace they are. */
    public static function person(string $userId, string $area): void
    {
        self::tell('user:'.$userId, ['area' => $area]);
    }

    /** @param array<string, mixed> $data */
    private static function tell(string $channel, array $data): void
    {
        $realtime = app(Realtime::class);
        if (! $realtime instanceof NullRealtime) {
            app(self::class)->afterCommit($channel, $data);
        }
    }

    /** @param array<string, mixed> $data */
    private function afterCommit(string $channel, array $data): void
    {
        $key = $channel.'|'.$data['area'];
        // the outermost transaction, on whichever database: nothing is told before all of it is there
        $transaction = app('db.transactions')->callbackApplicableTransactions()->first();
        if (! $transaction instanceof DatabaseTransactionRecord) {
            $this->publish([$key => [$channel, $data]]);

            return;
        }
        if (! isset($this->waiting[$transaction])) {
            $this->waiting[$transaction] = [];
            $transaction->addCallback(function () use ($transaction): void {
                $told = $this->waiting[$transaction] ?? [];
                unset($this->waiting[$transaction]);
                $this->publish($told);
            });
        }
        $told = $this->waiting[$transaction];
        $told[$key] = [$channel, $data];
        $this->waiting[$transaction] = $told;
    }

    /** @param array<string, array{0: string, 1: array<string, mixed>}> $told */
    private function publish(array $told): void
    {
        $messages = [];
        foreach ($told as $key => [$channel, $data]) {
            $again = $this->turn($key);
            if ($again !== null) {
                $messages[] = ['channel' => $channel, 'data' => ['type' => 'changed', ...$data, ...($again > 0 ? ['again' => $again] : [])]];
            }
        }
        if ($messages !== []) {
            app(Realtime::class)->publish($messages);
        }
    }

    /**
     * 0: tell it now. More: tell it, and that the screens look again after so many milliseconds. Null: nothing to tell, that
     * look comes after this change. Two keys with a time of their own rather than a counter: whichever is gone, the next
     * change is told.
     */
    private function turn(string $key): ?int
    {
        $now = hrtime(true) / 1e9;
        if (($this->covered[$key] ?? 0.0) > $now) {
            return null;
        }
        unset($this->covered[$key]);

        return $this->cached(function () use ($key, $now): ?int {
            if (Cache::add('live:'.$key, 1, self::WINDOW_SECONDS)) {
                return 0;
            }
            if (! Cache::add('live:'.$key.':again', 1, self::WINDOW_SECONDS)) {
                return null;
            }
            if (count($this->covered) >= self::REMEMBERED) {
                $this->covered = [];
            }
            $this->covered[$key] = $now + self::WINDOW_SECONDS;

            return self::WINDOW_SECONDS * 1000 + 100;
        });
    }

    /** @param Closure(): ?int $ask */
    private function cached(Closure $ask): ?int
    {
        try {
            return $ask();
        } catch (Throwable $e) {
            report($e);

            return 0; // Redis is away: rather one message too many
        }
    }
}
