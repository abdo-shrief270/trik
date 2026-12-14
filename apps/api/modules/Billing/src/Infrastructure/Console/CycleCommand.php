<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Console;

use App\Support\Features\Features;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Application\BillingCycle;
use Throwable;

/**
 * Hourly, on every shard (ADR 0015): runs the billing cycle (BillingCycle) inside each workspace that has the `billing`
 * feature on and needs it: no subscription yet (the trial starts), a trial reminder or end due, a period to close, a
 * retry due, or an export to delete. Ids are read on the owner connection; the work runs in each workspace. Sandbox
 * (System Lab) and suspended workspaces are skipped. One workspace failing is reported and doesn't stop the others.
 */
final class CycleCommand extends Command
{
    protected $signature = 'billing:cycle {--limit=5000}';

    protected $description = 'Start trials, send trial reminders, close billing periods, issue invoices and retry failed charges';

    public function handle(TenantContext $tenant, Shards $shards, BillingCycle $cycle): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $remind = max(0, ...array_map('intval', [0, ...(array) config('billing.trial.reminder_days', [])]));
        $now = now(); // the application's clock (not the database's): tests travel in time
        $totals = ['workspaces' => 0, 'invoices' => 0, 'charges' => 0, 'notices' => 0, 'failed' => 0];

        foreach ($shards->shardOwners() as $connection) {
            $ids = DB::connection($connection)->select(<<<'SQL'
                select w.id from workspaces w
                left join billing_subscriptions s on s.workspace_id = w.id
                where not w.sandbox and w.suspended_at is null and (
                    s.id is null
                    or (s.status = 'trialing' and s.trial_ends_at - make_interval(days => ?) <= ?)
                    or (s.status in ('active', 'past_due') and s.period_end <= ?)
                    or (s.status = 'past_due')
                    or exists (select 1 from billing_data_exports e where e.workspace_id = w.id and e.status = 'ready' and e.expires_at <= ?)
                )
                order by w.id limit ?
                SQL, [$remind, $now, $now, $now, $limit]);

            foreach ($ids as $row) {
                $workspaceId = (string) $row->id;
                if (! Features::enabled('billing', $workspaceId)) {
                    continue;
                }
                try {
                    $tenant->run($workspaceId, function () use ($cycle, &$totals): void {
                        foreach ($cycle->run() as $key => $n) {
                            $totals[$key] += $n;
                        }
                    });
                    $totals['workspaces']++;
                } catch (Throwable $e) {
                    report($e);
                    $totals['failed']++;
                }
            }
        }

        $this->info("Billing cycle: {$totals['workspaces']} workspace(s), {$totals['invoices']} invoice(s), {$totals['charges']} charge(s), {$totals['notices']} email(s), {$totals['failed']} failed.");

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
