<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Billing\Application\AdminBilling;
use Modules\Billing\Application\BillingStats;
use Modules\Billing\Application\Coupons;
use Modules\Billing\Application\PlanEditor;
use Modules\Billing\Application\Plans;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Application\WorkspaceDirectory;

/** Billing in Trik HQ (/v1/admin): read with platform.workspaces.view, money actions with platform.billing.manage + step-up. */
final class AdminBillingController
{
    public function show(string $workspace, WorkspaceDirectory $directory, AdminBilling $billing): JsonResponse
    {
        self::requireWorkspace($workspace, $directory);

        return response()->json(['data' => $billing->show($workspace)]);
    }

    public function extendTrial(Request $request, string $workspace, WorkspaceDirectory $directory, AdminBilling $billing): JsonResponse
    {
        self::requireWorkspace($workspace, $directory);
        $data = $request->validate(['days' => ['required', 'integer:strict', 'min:1', 'max:90'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $billing->extendTrial($workspace, (int) $data['days'], (string) $data['reason']);

        return response()->json(['data' => $billing->show($workspace)]);
    }

    public function credit(Request $request, string $workspace, WorkspaceDirectory $directory, AdminBilling $billing): JsonResponse
    {
        self::requireWorkspace($workspace, $directory);
        $data = $request->validate(['amount' => ['required', 'integer:strict', 'min:1', 'max:10000000'], 'reason' => ['required', 'string', 'min:3', 'max:500'],
            // minor units of this currency; default the subscription's (#147)
            'currency' => ['sometimes', 'string', Rule::in(Plans::CURRENCIES)]]);
        $billing->grantCredit($workspace, (int) $data['amount'], isset($data['currency']) ? (string) $data['currency'] : null, (string) $data['reason']);

        return response()->json(['data' => $billing->show($workspace)]);
    }

    public function coupon(Request $request, string $workspace, WorkspaceDirectory $directory, AdminBilling $billing): JsonResponse
    {
        self::requireWorkspace($workspace, $directory);
        $data = $request->validate(['code' => ['required', 'string', 'max:40'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $billing->applyCoupon($workspace, (string) $data['code'], (string) $data['reason']);

        return response()->json(['data' => $billing->show($workspace)]);
    }

    /**
     * Sets or clears (`currency: null`) the workspace's billing-currency override (#147, owner staff, step-up, a reason):
     * from the next term; the running paid term keeps its currency.
     */
    public function currency(Request $request, string $workspace, WorkspaceDirectory $directory, AdminBilling $billing): JsonResponse
    {
        self::requireWorkspace($workspace, $directory);
        $data = $request->validate(['currency' => ['present', 'nullable', 'string', Rule::in(Plans::CURRENCIES)], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $billing->setCurrency($workspace, isset($data['currency']) ? (string) $data['currency'] : null, (string) $data['reason']);

        return response()->json(['data' => $billing->show($workspace)]);
    }

    /**
     * The plan catalogue, hidden plans too (owner staff: platform.plans.manage), each with its subscriptions by status
     * and monthly revenue per currency (ui-refresh H15).
     */
    public function plans(PlanEditor $editor, BillingStats $stats): JsonResponse
    {
        $figures = $stats->plans();
        $empty = ['subscriptions' => array_fill_keys(BillingStats::STATUSES, 0), 'monthly_revenue' => []];
        $rows = array_map(fn (array $p): array => [
            ...$p,
            'subscriptions' => $figures[(string) $p['key']]['subscriptions'] ?? $empty['subscriptions'],
            'monthly_revenue' => (object) ($figures[(string) $p['key']]['monthly_revenue'] ?? []),
        ], $editor->list());
        $revenue = [];
        foreach ($figures as $f) {
            foreach ($f['monthly_revenue'] as $currency => $amount) {
                $revenue[$currency] = ($revenue[$currency] ?? 0) + $amount;
            }
        }

        ksort($revenue);

        return response()->json(['data' => $rows, 'meta' => [
            'workspaces' => array_sum(array_map(fn (array $f): int => $f['subscriptions']['trialing'] + $f['subscriptions']['active'] + $f['subscriptions']['past_due'], $figures)),
            'monthly_revenue' => (object) $revenue,
        ]]);
    }

    /**
     * Changes a plan (step-up, a reason, audited as billing.plan_changed). Only the fields sent change; a change applies
     * to new subscriptions and renewals (PlanEditor).
     */
    public function updatePlan(Request $request, string $plan, PlanEditor $editor): JsonResponse
    {
        $rules = ['reason' => ['required', 'string', 'min:3', 'max:500'],
            'name_en' => ['sometimes', 'string', 'min:1', 'max:60'], 'name_ar' => ['sometimes', 'string', 'min:1', 'max:60'],
            'active' => ['sometimes', 'boolean'],
            // per currency: {monthly_price, overage_price} in its minor units, or null to stop selling in it (#147)
            'prices' => ['sometimes', 'array:'.implode(',', Plans::CURRENCIES)]];
        foreach (PlanEditor::LIMITS as $field => [$min, $max]) {
            // strict: "12" and 12.0 are not numbers of anything
            $rules[$field] = ['sometimes', 'integer:strict', "min:{$min}", "max:{$max}"];
        }
        $data = $request->validate($rules);
        $extra = array_diff(array_keys((array) $request->json()->all()), array_keys($rules));
        if ($extra !== []) {
            throw Problem::invalid(array_fill_keys(array_values($extra), ['This field can\'t be changed.']));
        }
        if (array_key_exists('active', $data) && ! is_bool($request->json('active'))) {
            throw Problem::invalid(['active' => ['Must be true or false.']]);
        }
        $prices = self::prices($request);
        $reason = (string) $data['reason'];
        unset($data['reason'], $data['prices']);
        foreach (['name_en', 'name_ar'] as $name) {
            if (isset($data[$name])) {
                $data[$name] = trim((string) $data[$name]);
                if ($data[$name] === '') {
                    throw Problem::invalid([$name => ['Required.']]);
                }
            }
        }
        /** @var array{name_en?: string, name_ar?: string, monthly_price?: int, included_orders?: int, overage_price?: int, seats?: int, numbers?: int, daily_broadcast_limit?: int, annual_discount_percent?: int, active?: bool, sort_order?: int} $data */
        $editor->update($plan, $data, $reason, $prices);
        $updated = array_values(array_filter($editor->list(), fn (array $p): bool => $p['key'] === $plan));

        return response()->json(['data' => $updated[0] ?? throw Problem::notFound()]);
    }

    /**
     * `prices` of a plan change, checked strictly: currencies of Plans::CURRENCIES only, each null or exactly
     * {monthly_price, overage_price} as integers within PlanEditor::LIMITS.
     *
     * @return array<string, array{monthly_price: int, overage_price: int}|null>
     */
    private static function prices(Request $request): array
    {
        $raw = $request->json('prices');
        if ($raw === null) {
            return [];
        }
        if (! is_array($raw)) {
            throw Problem::invalid(['prices' => ['Must be an object of currencies.']]);
        }
        $out = [];
        foreach ($raw as $currency => $price) {
            if ($price === null) {
                $out[(string) $currency] = null;

                continue;
            }
            if (! is_array($price) || array_diff(array_keys($price), ['monthly_price', 'overage_price']) !== [] || ! array_key_exists('monthly_price', $price) || ! array_key_exists('overage_price', $price)) {
                throw Problem::invalid(["prices.{$currency}" => ['Needs monthly_price and overage_price, nothing else (or null).']]);
            }
            foreach (['monthly_price', 'overage_price'] as $field) {
                [$min, $max] = PlanEditor::LIMITS[$field];
                if (! is_int($price[$field]) || $price[$field] < $min || $price[$field] > $max) {
                    throw Problem::invalid(["prices.{$currency}.{$field}" => ["An integer from {$min} to {$max}."]]);
                }
            }
            $out[(string) $currency] = ['monthly_price' => $price['monthly_price'], 'overage_price' => $price['overage_price']];
        }

        return $out;
    }

    public function coupons(Coupons $coupons): JsonResponse
    {
        return response()->json(['data' => $coupons->list()]);
    }

    /** The latest coupon uses (ui-refresh H16). */
    public function couponUses(Request $request, BillingStats $stats): JsonResponse
    {
        $limit = (int) ($request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:100']])['limit'] ?? 20);

        return response()->json(['data' => $stats->couponUses($limit)]);
    }

    public function createCoupon(Request $request, Coupons $coupons, Plans $plans, PlatformAudit $audit, StaffContext $staff): JsonResponse
    {
        /** @var array{code: string, kind: string, value: int, currency?: string|null, duration: string, duration_months?: int|null, plans?: list<string>|null, partner?: string|null, expires_at?: string|null, max_uses?: int|null, reason: string} $data */
        $data = $request->validate([
            'code' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'kind' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'integer:strict', 'min:1', $request->input('kind') === 'percent' ? 'max:100' : 'max:100000000'],
            // a fixed amount's currency (#147; EGP when left out, as before); a percent code has none
            'currency' => ['sometimes', 'nullable', 'string', Rule::in(Plans::CURRENCIES), Rule::prohibitedIf($request->input('kind') === 'percent')],
            'duration' => ['required', Rule::in(['once', 'repeating', 'forever'])],
            'duration_months' => ['required_if:duration,repeating', 'nullable', 'integer:strict', 'min:1', 'max:36'],
            'plans' => ['sometimes', 'nullable', 'array', 'max:10'],
            'plans.*' => ['string', Rule::in(array_map(fn ($p): string => $p->key, $plans->all()))],
            'partner' => ['sometimes', 'nullable', 'string', 'max:120'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'max_uses' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $coupon = $coupons->create($data, $staff->userId());
        $audit->record('billing.coupon_created', (string) $staff->email(), ['coupon', (string) $coupon['id']], null, null, $data['reason'],
            ['code' => $coupon['code'], 'kind' => $coupon['kind'], 'value' => $coupon['value'], 'currency' => $coupon['currency'], 'duration' => $coupon['duration'], 'max_uses' => $coupon['max_uses']]);

        return response()->json(['data' => $coupon], 201);
    }

    public function deactivateCoupon(Request $request, string $coupon, Coupons $coupons, PlatformAudit $audit, StaffContext $staff): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $found = $coupons->deactivate($coupon) ?? throw Problem::notFound();
        $audit->record('billing.coupon_deactivated', (string) $staff->email(), ['coupon', $coupon], null, null, (string) $data['reason'], ['code' => $found['code']]);

        return response()->json(['data' => $found]);
    }

    private static function requireWorkspace(string $id, WorkspaceDirectory $directory): void
    {
        if (! Str::isUuid($id) || ! $directory->exists($id)) {
            throw Problem::notFound();
        }
    }
}
