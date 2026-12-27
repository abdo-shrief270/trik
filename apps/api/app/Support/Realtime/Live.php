<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use App\Support\Authorization\WorkspacePermissions;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Http\Request;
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
 *  - **Nobody has to remember it:** a write to a table of config/live.php tells its area by itself (wrote()). changed() is for what
 *    isn't written inside the workspace, or isn't a table.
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

    private const int IDS_AT_ONCE = 100;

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

    /**
     * What this member may do in the workspace changed, or they are no longer in it: their screens read it again and ask for another
     * token, and their open connections leave what the role no longer opens. (An app that doesn't ask keeps its old token for ten
     * minutes at most.)
     */
    public static function accessChanged(string $userId, string $workspaceId): void
    {
        if (app(Realtime::class) instanceof NullRealtime) {
            return;
        }
        self::person($userId, 'access');
        $leave = static function () use ($userId, $workspaceId): void {
            try {
                $open = LiveChannels::of($workspaceId, app(WorkspacePermissions::class)->access($workspaceId, $userId));
                app(Realtime::class)->leave($userId, array_values(array_diff(LiveChannels::all($workspaceId), $open)));
            } catch (Throwable $e) {
                report($e);
            }
        };
        $transaction = app('db.transactions')->callbackApplicableTransactions()->first();
        $transaction instanceof DatabaseTransactionRecord ? $transaction->addCallback($leave) : $leave();
    }

    /** Something changed on Trik HQ's screens of this area. */
    public static function staff(string $area): void
    {
        self::tell(self::staffChannel($area), ['area' => $area]);
    }

    public static function staffChannel(string $area): string
    {
        return 'workspace:hq:'.$area;
    }

    /**
     * These tables were written to: whichever areas they belong to (config/live.php) changed, in the active workspace and in Trik HQ.
     * Never fails the write. Not while the API answers a read: what a read writes down (a count it kept, a health it refreshed)
     * would make every screen read again, and that read the next.
     *
     * @param  list<string>  $tables
     */
    public static function wrote(array $tables): void
    {
        if ($tables === [] || self::answersARead()) {
            return;
        }
        foreach ($tables as $table) {
            [$area, $staff] = [config("live.tables.{$table}"), config("live.hq.tables.{$table}")];
            if ((! is_string($area) && ! is_string($staff)) || app(Realtime::class) instanceof NullRealtime) {
                continue;
            }
            if (is_string($staff)) {
                self::staff($staff);
            }
            $workspaceId = app(TenantContext::class)->id();
            if (is_string($area) && $workspaceId !== null) {
                self::changed($workspaceId, $area);
            }
        }
    }

    private static function answersARead(): bool
    {
        $request = app()->bound('request') ? app('request') : null;

        // a job and a command have a request without a route
        return $request instanceof Request && $request->route() !== null && $request->isMethodSafe() && $request->is('v1/*');
    }

    /**
     * An event with ids for a channel that has events of its own: those of one transaction go out together after the commit, as
     * `{"type": …, "ids": […]}`.
     */
    public static function these(string $channel, string $type, string $id): void
    {
        if (app(Realtime::class) instanceof NullRealtime) {
            return;
        }
        app(self::class)->after('ids|'.$channel.'|'.$type, static function (?array $before) use ($channel, $type, $id): array {
            $ids = $before === null ? [] : $before[1]['ids'];

            return [$channel, ['type' => $type, 'ids' => [...$ids, $id]]];
        });
    }

    /** @param array<string, mixed> $data */
    private static function tell(string $channel, array $data): void
    {
        $realtime = app(Realtime::class);
        if (! $realtime instanceof NullRealtime) {
            app(self::class)->after($channel.'|'.$data['area'], static fn (): array => [$channel, $data]);
        }
    }

    /**
     * @param  Closure(array{0: string, 1: array<string, mixed>}|null): array{0: string, 1: array<string, mixed>}  $message  given what waits under this key already
     */
    private function after(string $key, Closure $message): void
    {
        // the outermost transaction, on whichever database: nothing is told before all of it is there
        $transaction = app('db.transactions')->callbackApplicableTransactions()->first();
        if (! $transaction instanceof DatabaseTransactionRecord) {
            $this->publish([$key => $message(null)]);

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
        $told[$key] = $message($told[$key] ?? null);
        $this->waiting[$transaction] = $told;
    }

    /** @param array<string, array{0: string, 1: array<string, mixed>}> $told */
    private function publish(array $told): void
    {
        $messages = [];
        foreach ($told as $key => [$channel, $data]) {
            if (isset($data['ids'])) {
                foreach (array_chunk((array) $data['ids'], self::IDS_AT_ONCE) as $ids) {
                    $messages[] = ['channel' => $channel, 'data' => [...$data, 'ids' => $ids]];
                }

                continue;
            }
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
