<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure\Console;

use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\Analytics\Application\Digest;
use Modules\Analytics\Application\Jobs\SendDigestJob;
use Modules\Analytics\Application\Jobs\SendScheduledReportJob;
use Throwable;

/**
 * Every 15 minutes, on every shard: queues the daily digest (#226) of each workspace whose local time has passed the
 * digest hour and whose day isn't done yet, and each scheduled report (#227) that is due. Ids only on the owner
 * connection, then a job inside each workspace. Suspended and System Lab workspaces are skipped (digests and scheduled
 * reports). Old digest rows (60 days) are pruned on the shard's first tick of the day.
 */
final class ReportsTickCommand extends Command
{
    protected $signature = 'analytics:tick {--limit=2000}';

    protected $description = 'Queue the daily digests and the scheduled reports that are due';

    /** True for the shard's first tick of the (UTC) day; with the cache down, every tick prunes (as before). */
    public static function firstTickToday(int $shard): bool
    {
        try {
            return Cache::add('analytics:digest-prune:'.$shard.':'.now()->utc()->toDateString(), true, now()->addDays(2));
        } catch (Throwable $e) {
            Log::warning('analytics.prune_cache_unavailable', ['error' => $e::class]);

            return true;
        }
    }

    public function handle(Shards $shards, TenantContext $tenant): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $digests = 0;
        $reports = 0;

        $shards->eachOwner(function (Connection $db, int $shard) use ($tenant, $limit, &$digests, &$reports): void {
            $due = $db->select(<<<'SQL'
                select w.id, (now() at time zone w.timezone)::date - 1 as day from workspaces w
                where w.shard = ? and w.suspended_at is null and not w.sandbox
                  and extract(hour from now() at time zone w.timezone) >= ?
                  and not exists (select 1 from analytics_digest_runs r where r.workspace_id = w.id and r.day = (now() at time zone w.timezone)::date - 1)
                order by w.id limit ?
                SQL, [$shard, Digest::hour(), $limit]);
            foreach ($due as $row) {
                $tenant->run((string) $row->id, function () use ($row): void {
                    SendDigestJob::dispatch((string) $row->id, (string) $row->day);
                });
                $digests++;
            }

            // System Lab (sandbox) workspaces get no scheduled report, as they get no digest
            $schedules = $db->select(
                'select s.id, s.workspace_id from analytics_report_schedules s join workspaces w on w.id = s.workspace_id and w.suspended_at is null and not w.sandbox'
                .' where s.enabled and s.next_run_at <= now() order by s.next_run_at limit ?',
                [$limit],
            );
            foreach ($schedules as $row) {
                $tenant->run((string) $row->workspace_id, function () use ($row): void {
                    SendScheduledReportJob::dispatch((string) $row->id);
                });
                $reports++;
            }

            // the old digest rows once a day per shard, not every 15 minutes (the delete scans the table)
            if (self::firstTickToday($shard)) {
                $db->statement('delete from analytics_digest_runs where day < current_date - 60');
                $db->statement('delete from analytics_digest_sends where day < current_date - 60');
            }
        });

        $this->info("Queued {$digests} digest(s) and {$reports} scheduled report(s).");

        return self::SUCCESS;
    }
}
