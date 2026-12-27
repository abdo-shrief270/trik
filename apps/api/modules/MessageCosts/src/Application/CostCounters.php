<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Application;

use App\Support\Database\Kept;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\MessageCosts\Application\Jobs\BudgetAlertsJob;
use Modules\MessageCosts\Domain\BudgetLevels;
use Modules\MessageCosts\Domain\Market;
use Modules\MessageCosts\Domain\PricingCategory;
use Modules\WhatsApp\Application\Events\DeliveredMessage;
use Modules\WhatsApp\Application\Events\MessagesDelivered;
use Throwable;

/**
 * The live cost meter's writer (#133): listens to MessagesDelivered INSIDE the webhook batch's transaction and moves
 * the counters with ONE statement for the batch, whatever its size: the messages are grouped (number, category,
 * market, source, broadcast, why free, a 15-minute slot) in PHP, then one upsert prices each group from the rate
 * catalog as of its day (the workspace's time zone), adds it to `message_costs_daily` and `message_costs_broadcasts`,
 * and returns the month's spend next to the budget so a crossed alert level queues BudgetAlertsJob (after commit).
 * The statement runs in a savepoint (see isolated()): a failure in costs never costs the batch its messages.
 * Idempotent on webhook replay: WebhookBatchProcessor only passes messages whose status moved to delivered/read in
 * this batch (UPDATE … RETURNING old/new under the row lock), so a status delivered twice is counted once.
 *
 * How a message is priced:
 *  - Meta's `pricing` on the status decides: its category; free when `billable` is false or its type is free
 *    (`free_entry_point` → entry_point, subtype `free_tier` → free_tier, `free_customer_service` → service_window).
 *  - Without it (Lab, Fake, a status without pricing): a broadcast is marketing, another template utility, anything
 *    else service, counted in the number's free service tier.
 */
final class CostCounters
{
    public function __construct(private readonly Realtime $realtime) {}

    public function handle(MessagesDelivered $event): void
    {
        $groups = [];
        foreach ($event->messages as $m) {
            [$category, $free] = self::classify($m);
            $slot = intdiv($m->at->getTimestamp(), 900) * 900;
            $key = implode('|', [$m->numberId, $slot, $category->value, Market::fromPhone($m->contactPhone)->value, $m->source, $m->broadcastId ?? '', $free ?? '']);
            $groups[$key] = ($groups[$key] ?? 0) + 1;
        }

        $rows = [];
        foreach ($groups as $key => $n) {
            [$number, $slot, $category, $market, $source, $broadcast, $free] = explode('|', $key);
            $rows[] = [$number, Carbon::createFromTimestampUTC((int) $slot)->toIso8601String(), $category, $market, $source,
                $broadcast === '' ? null : $broadcast, $free === '' ? null : $free, (string) $n];
        }
        $columns = array_map(fn (int $i): string => Kept::array(array_column($rows, $i)), range(0, 7));

        $ws = $event->workspaceId;
        $row = self::isolated(fn (): mixed => Kept::select(self::SQL, [...$columns, $ws, $ws, $ws, $ws, $ws, $ws])[0] ?? null);
        if ($row === false) {
            return; // reported: the batch goes on uncounted
        }

        if ($row !== null && ($row->monthly_micros !== null || self::ints($row->categories) !== [])) {
            $month = (string) $row->month;
            $crossed = BudgetLevels::crossed(
                $row->monthly_micros === null ? null : (int) $row->monthly_micros,
                self::ints($row->categories),
                (int) $row->spent,
                self::ints($row->spent_by_category),
                BudgetLevels::alertedIn($month, is_string($row->alerted) ? json_decode($row->alerted, true) : null),
            );
            if ($crossed !== []) {
                BudgetAlertsJob::dispatch($ws)->afterCommit();
            }
        }

        DB::afterCommit(function () use ($ws): void {
            try {
                // no amounts on the inbox channel (agents listen there too): clients with the reports permission re-read the meter
                $this->realtime->publish([['channel' => 'inbox:'.$ws, 'data' => ['type' => 'message_costs.changed']]]);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Runs the counters' statement in its own savepoint: a failure here (a deadlock with another batch, a bad rate row)
     * is reported and rolled back alone, and the webhook batch still commits its messages and statuses. The cost of
     * that batch is then not counted (the statuses moved on, so a replay won't count it either): the meter is best
     * effort, message intake is not. Outside a transaction (tests calling the listener directly) it just runs.
     *
     * @param  callable(): mixed  $statement
     * @return mixed the statement's result, or false when it failed
     */
    private static function isolated(callable $statement): mixed
    {
        if (DB::transactionLevel() === 0) {
            return $statement();
        }

        DB::statement('savepoint message_costs');
        try {
            $row = $statement();
            DB::statement('release savepoint message_costs');

            return $row;
        } catch (Throwable $e) {
            DB::statement('rollback to savepoint message_costs');
            report($e);

            return false;
        }
    }

    /**
     * The rated category, and why the message was free (null: billable).
     *
     * @return array{0: PricingCategory, 1: 'entry_point'|'free_tier'|'service_window'|'free'|null}
     */
    public static function classify(DeliveredMessage $m): array
    {
        $category = PricingCategory::fromMeta($m->pricingCategory)
            ?? ($m->template ? ($m->source === 'campaign' ? PricingCategory::Marketing : PricingCategory::Utility) : PricingCategory::Service);

        if ($m->pricingBillable === null && $m->pricingType === null) {
            return [$category, $category === PricingCategory::Service ? 'free_tier' : null];
        }

        $type = strtolower((string) $m->pricingType);
        $free = match (true) {
            $type === 'free_entry_point' || strtolower((string) $m->pricingCategory) === 'referral_conversion' => 'entry_point',
            strtolower((string) $m->pricingSubtype) === 'free_tier' => 'free_tier',
            $type === 'free_customer_service' || $type === 'free_group_customer_service' => 'service_window',
            $m->pricingBillable === false || str_starts_with($type, 'free') => 'free',
            default => null,
        };

        return [$category, $free];
    }

    /** @return array<string, int> */
    public static function ints(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;
        $out = [];
        foreach (is_array($decoded) ? $decoded : [] as $k => $v) {
            if (is_numeric($v)) {
                $out[(string) $k] = (int) $v;
            }
        }

        return $out;
    }

    /**
     * One statement: price the groups, add them to the daily and broadcast counters, and read the month's spend beside
     * the budget (only when the workspace has one). Bindings: an array for each column of `v`, then the workspace six times.
     */
    private const string SQL = <<<'SQL'
        with v as (
            select * from unnest(?::uuid[], ?::timestamptz[], ?::text[], ?::text[], ?::text[], ?::uuid[], ?::text[], ?::int[]) as v (number_id, at, category, market, source, broadcast_id, free_reason, n)
        ),
        z as (select coalesce((select timezone from workspaces where id = ?::uuid), 'Africa/Cairo') as tz),
        p as (
            select v.*, (v.at at time zone z.tz)::date as day,
                   case when v.free_reason is not null then 0 else coalesce((
                       select r.rate_micros from message_costs_rates r
                       where r.market in (v.market, 'other') and r.category = v.category and r.effective_from <= (v.at at time zone z.tz)::date
                       order by (r.market = v.market) desc, r.effective_from desc limit 1), 0) end::bigint as rate
            from v cross join z
        ),
        d as (
            insert into message_costs_daily as t (workspace_id, day, number_id, category, source, market, billable, free, free_tier, cost_micros, updated_at)
            select ?::uuid, day, number_id, category, source, market,
                   coalesce(sum(n) filter (where free_reason is null), 0), coalesce(sum(n) filter (where free_reason is not null), 0),
                   coalesce(sum(n) filter (where free_reason = 'free_tier'), 0), sum(n * rate), now()
            from p group by day, number_id, category, source, market
            order by day, number_id, category, source, market -- the same lock order in every batch: no deadlocks between two
            on conflict (workspace_id, day, number_id, category, source, market) do update set
                billable = t.billable + excluded.billable, free = t.free + excluded.free, free_tier = t.free_tier + excluded.free_tier,
                cost_micros = t.cost_micros + excluded.cost_micros, updated_at = excluded.updated_at
            returning 1
        ),
        b as (
            insert into message_costs_broadcasts as t (workspace_id, broadcast_id, billable, free, cost_micros, updated_at)
            select ?::uuid, broadcast_id, coalesce(sum(n) filter (where free_reason is null), 0), coalesce(sum(n) filter (where free_reason is not null), 0), sum(n * rate), now()
            from p where broadcast_id is not null group by broadcast_id order by broadcast_id
            on conflict (workspace_id, broadcast_id) do update set
                billable = t.billable + excluded.billable, free = t.free + excluded.free, cost_micros = t.cost_micros + excluded.cost_micros, updated_at = excluded.updated_at
            returning 1
        ),
        m as (select date_trunc('month', now() at time zone z.tz)::date as start from z),
        spent as (
            select u.category, sum(u.c) as c from (
                select category, cost_micros as c from message_costs_daily, m where workspace_id = ?::uuid and day >= m.start
                union all
                select category, n * rate from p, m where day >= m.start
            ) u group by u.category
        )
        select (select count(*) from d) + (select count(*) from b) as written,
               bu.monthly_micros, bu.categories::text as categories, bu.alerted::text as alerted,
               to_char((select start from m), 'YYYY-MM') as month,
               (select coalesce(sum(c), 0) from spent) as spent,
               (select coalesce(jsonb_object_agg(category, c), '{}') from spent)::text as spent_by_category
        from message_costs_budgets bu where bu.workspace_id = ?::uuid
        union all
        select (select count(*) from d) + (select count(*) from b), null, null, null, null, 0, null
        where not exists (select 1 from message_costs_budgets where workspace_id = ?::uuid)
        SQL;
}
