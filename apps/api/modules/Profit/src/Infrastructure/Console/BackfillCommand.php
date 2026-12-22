<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Console;

use App\Support\Features\Features;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Profit\Application\Recompute;

/**
 * Computes the profit of a workspace's past days (#584 follow-up): for a workspace that turned `profit` on with orders
 * already in place and no new order, cost or rate since, nothing would ever compute those days, and `profit:tick` (which
 * settles workspaces with recent computed days) would have nothing to settle. Queues, inside each workspace, the job that
 * finds the days with orders or spend from `--days` back (bounded by PROFIT_RECOMPUTE_DAYS) and recomputes each one.
 *
 * Staggered (review of #593): each workspace's job starts `--stagger` seconds after the previous one, and its day jobs
 * (up to PROFIT_RECOMPUTE_DAYS) are spread over those seconds, instead of every workspace's days landing on the queue
 * with the same delay. `--all` queues at most `--limit` workspaces a run and remembers where it stopped (the cache), so
 * the next run continues after the last workspace queued and starts its delays after the previous run's last one;
 * `--restart` starts from the first workspace again, `--after` from a given id.
 *
 * Idempotent: a day's computation replaces that day's results, and the jobs are unique while queued. `--all` reads
 * workspace ids from the catalog in chunks (keyset by id) and skips suspended workspaces and those without `profit`.
 */
final class BackfillCommand extends Command
{
    private const string CURSOR = 'profit:backfill:after';

    private const string FREE_AT = 'profit:backfill:free-at';

    protected $signature = 'profit:backfill
        {workspace? : One workspace id}
        {--all : Every workspace with the profit feature}
        {--days= : How many days back (default and maximum: PROFIT_RECOMPUTE_DAYS)}
        {--chunk=500 : Workspace ids read at a time}
        {--limit=100 : With --all, workspaces queued in this run (the next run continues)}
        {--stagger=60 : Seconds between two workspaces; each one\'s days are spread over them}
        {--after= : With --all, start after this workspace id}
        {--restart : With --all, start from the first workspace again}';

    protected $description = 'Queue the profit computation of past days for one workspace or all';

    public function handle(Recompute $recompute): int
    {
        $workspace = $this->argument('workspace');
        $all = (bool) $this->option('all');
        if (is_string($workspace) === $all) {
            $this->error('Give one workspace id, or --all.');

            return self::FAILURE;
        }
        $max = max(1, (int) config('profit.recompute_days', 400));
        $days = $this->option('days');
        $days = is_numeric($days) ? max(1, min($max, (int) $days)) : $max;
        $chunk = max(1, min(5000, (int) $this->option('chunk')));
        $limit = max(1, min(10000, (int) $this->option('limit')));
        $stagger = max(0, min(3600, (int) $this->option('stagger')));

        if (is_string($workspace)) {
            $row = Str::isUuid($workspace) ? Catalog::table('workspaces')->where('id', $workspace)->first(['id', 'suspended_at']) : null;
            if ($row === null) {
                $this->error('No such workspace.');

                return self::FAILURE;
            }
            if ((((array) $row)['suspended_at'] ?? null) !== null || ! Features::enabled('profit', $workspace)) {
                $this->warn('The workspace is suspended or does not have the profit feature: nothing queued.');

                return self::SUCCESS;
            }
            $this->queue($recompute, $workspace, $days, 0, $stagger);
            $this->info("Queued the profit of the last {$days} day(s) for 1 workspace.");

            return self::SUCCESS;
        }

        $after = $this->option('after');
        if (is_string($after) && $after !== '' && ! Str::isUuid($after)) {
            $this->error('--after takes a workspace id.');

            return self::FAILURE;
        }
        if ((bool) $this->option('restart')) {
            self::forget();
        }
        $after = is_string($after) && $after !== '' ? strtolower($after) : (self::cached(self::CURSOR) ?? '00000000-0000-0000-0000-000000000000');
        // the previous run's last workspace starts at free-at: this run's first one starts after it
        $freeAt = self::cached(self::FREE_AT);
        $offset = is_numeric($freeAt) ? max(0, (int) $freeAt - now()->getTimestamp()) : 0;

        $queued = 0;
        $finished = false;
        while ($queued < $limit) {
            $ids = Catalog::table('workspaces')->whereNull('suspended_at')->where('id', '>', $after)
                ->orderBy('id')->limit($chunk)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
            foreach ($ids as $id) {
                $after = $id;
                if (Features::enabled('profit', $id)) {
                    $this->queue($recompute, $id, $days, $offset + $queued * $stagger, $stagger);
                    $queued++;
                    if ($queued >= $limit) {
                        break;
                    }
                }
            }
            if (count($ids) < $chunk && ($ids === [] || $after === $ids[array_key_last($ids)])) {
                $finished = true;
                break;
            }
        }

        if ($finished) {
            self::forget();
            $this->info("Queued the profit of the last {$days} day(s) for {$queued} workspace(s). Every workspace is queued.");

            return self::SUCCESS;
        }
        self::put(self::CURSOR, $after);
        self::put(self::FREE_AT, (string) (now()->getTimestamp() + $offset + $queued * $stagger));
        $this->info("Queued the profit of the last {$days} day(s) for {$queued} workspace(s). Run it again to continue after {$after}.");

        return self::SUCCESS;
    }

    /** Recompute::since queues RecomputeProfitSince inside the workspace (the job carries it), `$after` seconds from now. */
    private function queue(Recompute $recompute, string $workspaceId, int $days, int $after, int $spread): void
    {
        $recompute->since($workspaceId, CarbonImmutable::now($recompute->timezone($workspaceId))->subDays($days)->toDateString(), $after, $spread);
    }

    private static function cached(string $key): ?string
    {
        $value = Cache::get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function put(string $key, string $value): void
    {
        Cache::put($key, $value, now()->addDays(7));
    }

    private static function forget(): void
    {
        Cache::forget(self::CURSOR);
        Cache::forget(self::FREE_AT);
    }
}
