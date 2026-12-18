<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Console;

use App\Support\Features\Features;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Profit\Application\Recompute;

/**
 * Computes the profit of a workspace's past days (#584 follow-up): for a workspace that turned `profit` on with orders
 * already in place and no new order, cost or rate since, nothing would ever compute those days, and `profit:tick` (which
 * settles workspaces with recent computed days) would have nothing to settle. Queues, inside each workspace, the job that
 * finds the days with orders or spend from `--days` back (bounded by PROFIT_RECOMPUTE_DAYS) and recomputes each one.
 *
 * Idempotent: a day's computation replaces that day's results, and the jobs are unique while queued. `--all` reads
 * workspace ids from the catalog in chunks (keyset by id) and skips suspended workspaces and those without `profit`.
 */
final class BackfillCommand extends Command
{
    protected $signature = 'profit:backfill
        {workspace? : One workspace id}
        {--all : Every workspace with the profit feature}
        {--days= : How many days back (default and maximum: PROFIT_RECOMPUTE_DAYS)}
        {--chunk=500 : Workspace ids read at a time}';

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
            $this->queue($recompute, $workspace, $days);
            $this->info("Queued the profit of the last {$days} day(s) for 1 workspace.");

            return self::SUCCESS;
        }

        $queued = 0;
        $after = '00000000-0000-0000-0000-000000000000';
        do {
            $ids = Catalog::table('workspaces')->whereNull('suspended_at')->where('id', '>', $after)
                ->orderBy('id')->limit($chunk)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
            foreach ($ids as $id) {
                if (Features::enabled('profit', $id)) {
                    $this->queue($recompute, $id, $days);
                    $queued++;
                }
            }
            $after = $ids === [] ? $after : $ids[array_key_last($ids)];
        } while (count($ids) === $chunk);

        $this->info("Queued the profit of the last {$days} day(s) for {$queued} workspace(s).");

        return self::SUCCESS;
    }

    /** Recompute::since queues RecomputeProfitSince inside the workspace (the job carries it). */
    private function queue(Recompute $recompute, string $workspaceId, int $days): void
    {
        $recompute->since($workspaceId, CarbonImmutable::now($recompute->timezone($workspaceId))->subDays($days)->toDateString());
    }
}
