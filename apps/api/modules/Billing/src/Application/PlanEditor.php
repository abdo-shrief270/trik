<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Http\Problem;
use App\Support\Identity\UserLookup;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\Plan;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;

/**
 * Editing the plan catalogue in Trik HQ (owner staff: `platform.plans.manage`, a fresh step-up code and a reason).
 *
 * **The rule:** a change applies to new subscriptions and from each subscription's next renewal, never to a term that
 * is running. Each subscription keeps a copy of its plan's terms from when its term began (`billing_subscriptions.terms`,
 * Plans::snapshot): invoices, the bundle, the overage price and the daily broadcast limit read that copy. A plan taken
 * off sale (`active = false`) disappears from the public catalogue and can't be chosen; those on it keep it.
 *
 * Prices per currency (#147): `prices` sets a plan's monthly and overage price in SAR, AED or USD (minor units, rows of
 * `billing_plan_prices`), or stops selling it in one (null; workspaces billed in that currency no longer see it,
 * subscribers keep their copy until they renew). EGP is the plan row's own `monthly_price` / `overage_price` (as before,
 * and what the previous release reads): `prices.EGP` sets those, and it can't be removed.
 *
 * Every change is one catalog transaction: the row locked, `version` + 1, the cache generation bumped (Plans::invalidate)
 * and `billing.plan_changed` written to the HQ audit log with the fields before and after.
 */
final class PlanEditor
{
    /** The fields HQ can change, with their bounds (the table's checks say the same). */
    public const array LIMITS = [
        'monthly_price' => [0, 100_000_000],
        'included_orders' => [0, 10_000_000],
        'overage_price' => [0, 100_000],
        'seats' => [1, 10_000],
        'numbers' => [1, 1_000],
        'daily_broadcast_limit' => [0, 1_000_000],
        'annual_discount_percent' => [0, 100],
        'sort_order' => [0, 10_000],
    ];

    public function __construct(
        private readonly Plans $plans,
        private readonly PlatformAudit $audit,
        private readonly StaffContext $staff,
        private readonly UserLookup $users,
    ) {}

    /** @return list<array<string, mixed>> every plan, hidden ones too, read from the catalog (not the cache) */
    public function list(): array
    {
        $rows = collect(Plans::read());
        $by = $this->users->find(array_values(array_unique(array_filter($rows->pluck('updated_by')->map(fn (mixed $id): string => (string) $id)->all()))));

        return array_values($rows->map(function (array $r) use ($by): array {
            $plan = Plans::plan($r);
            $staffId = $r['updated_by'] !== null ? (string) $r['updated_by'] : null;

            return [
                ...$this->plans->present($plan->in('EGP') ?? $plan),
                'prices' => (object) array_map(static fn (array $p): array => [
                    'monthly_price' => $p['monthly_price'],
                    'annual_price' => intdiv($p['monthly_price'] * 12 * (100 - $plan->annualDiscountPercent), 100),
                    'overage_price' => $p['overage_price'],
                ], $plan->prices),
                'active' => $plan->active,
                'sort_order' => $plan->sortOrder,
                'version' => $plan->version,
                'updated_at' => CarbonImmutable::parse((string) $r['updated_at'])->toIso8601String(),
                'updated_by' => $staffId === null ? null : ['id' => $staffId, 'email' => $by[$staffId]['email'] ?? null],
            ];
        })->all());
    }

    /**
     * Changes the given fields of one plan (unknown keys were refused by the request's validation).
     *
     * @param  array{name_en?: string, name_ar?: string, monthly_price?: int, included_orders?: int, overage_price?: int, seats?: int, numbers?: int, daily_broadcast_limit?: int, annual_discount_percent?: int, active?: bool, sort_order?: int}  $changes
     * @param  array<string, array{monthly_price: int, overage_price: int}|null>  $prices  per currency; null stops selling in it (not EGP)
     *
     * @throws Problem 404 unknown plan; 409 plan-trial-hidden (the trial plan can't be taken off sale); 422 a price conflict
     */
    public function update(string $key, array $changes, string $reason, array $prices = []): void
    {
        Catalog::transaction(function () use ($key, $changes, $reason, $prices): void {
            $row = Catalog::table('billing_plans')->where('key', $key)->lockForUpdate()->first() ?? throw Problem::notFound();
            $current = (array) $row;
            if (($changes['active'] ?? true) === false && $key === $this->plans->trialPlan()) {
                throw Problem::conflict('plan-trial-hidden', 'This plan is the trial plan: it stays on sale.');
            }
            // EGP is also the plan row's own price (the previous release reads it): one change, two places, never two values
            if (array_key_exists('EGP', $prices)) {
                $egp = $prices['EGP'] ?? throw Problem::invalid(['prices.EGP' => ['Plans keep an EGP price.']]);
                foreach (['monthly_price', 'overage_price'] as $field) {
                    if (isset($changes[$field]) && $changes[$field] !== $egp[$field]) {
                        throw Problem::invalid([$field => ['Differs from prices.EGP.'.$field.'.']]);
                    }
                    $changes[$field] = $egp[$field];
                }
                unset($prices['EGP']);
            }

            $before = [];
            $after = [];
            foreach ($changes as $field => $value) {
                $old = is_bool($value) ? (bool) $current[$field] : (is_int($value) ? (int) $current[$field] : (string) $current[$field]);
                if ($old !== $value) {
                    $before[$field] = $old;
                    $after[$field] = $value;
                }
            }
            [$pricesBefore, $pricesAfter] = $this->priceChanges($key, $prices);
            if ($after === [] && $pricesAfter === []) {
                return; // nothing changes: no new version, nothing to audit
            }
            if ($pricesAfter !== []) {
                $before['prices'] = $pricesBefore;
                $after['prices'] = $pricesAfter;
            }

            $version = (int) $current['version'] + 1;
            $columns = array_diff_key($after, ['prices' => true]);
            // monthly_price / overage_price are the EGP price
            Catalog::table('billing_plans')->where('key', $key)->update([...$columns, 'version' => $version, 'updated_by' => $this->staff->userId(), 'updated_at' => now()]);
            $this->writePrices($key, $pricesAfter);
            // a new cache generation now (Redis down: the change rolls back) and again once committed
            Plans::invalidate();

            $monthly = (int) ($after['monthly_price'] ?? $current['monthly_price']);
            $discount = (int) ($after['annual_discount_percent'] ?? $current['annual_discount_percent']);
            $this->audit->record('billing.plan_changed', (string) $this->staff->email(), ['plan', $key], null, null, $reason, [
                'plan' => $key,
                'version' => $version,
                'before' => $before,
                'after' => $after,
                'annual_price' => (new Plan($key, $key, $monthly, 0, 0, 1, 1, $discount))->price(Interval::Year),
                'applies' => 'new subscriptions and renewals',
            ]);
        });
    }

    /**
     * The prices that change, as they were and as they will be (null: not sold in that currency).
     *
     * @param  array<string, array{monthly_price: int, overage_price: int}|null>  $prices
     * @return array{0: array<string, array{monthly_price: int, overage_price: int}|null>, 1: array<string, array{monthly_price: int, overage_price: int}|null>}
     */
    private function priceChanges(string $key, array $prices): array
    {
        if ($prices === []) {
            return [[], []];
        }
        $existing = [];
        foreach (Catalog::table('billing_plan_prices')->where('plan_key', $key)->lockForUpdate()->get() as $p) {
            $existing[(string) $p->currency] = ['monthly_price' => (int) $p->monthly_price, 'overage_price' => (int) $p->overage_price];
        }
        $before = [];
        $after = [];
        foreach ($prices as $currency => $price) {
            $old = $existing[$currency] ?? null;
            if ($old !== $price) {
                $before[$currency] = $old;
                $after[$currency] = $price;
            }
        }

        return [$before, $after];
    }

    /** @param array<string, array{monthly_price: int, overage_price: int}|null> $prices */
    private function writePrices(string $key, array $prices): void
    {
        foreach ($prices as $currency => $price) {
            if ($price === null) {
                Catalog::table('billing_plan_prices')->where('plan_key', $key)->where('currency', $currency)->delete();

                continue;
            }
            Catalog::table('billing_plan_prices')->upsert([[
                'plan_key' => $key, 'currency' => $currency, ...$price, 'updated_by' => $this->staff->userId(), 'created_at' => now(), 'updated_at' => now(),
            ]], ['plan_key', 'currency'], ['monthly_price', 'overage_price', 'updated_by', 'updated_at']);
        }
    }
}
