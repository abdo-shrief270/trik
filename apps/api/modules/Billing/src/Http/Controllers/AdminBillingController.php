<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Billing\Application\AdminBilling;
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
        $data = $request->validate(['amount' => ['required', 'integer:strict', 'min:1', 'max:10000000'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $billing->grantCredit($workspace, (int) $data['amount'], (string) $data['reason']);

        return response()->json(['data' => $billing->show($workspace)]);
    }

    public function coupon(Request $request, string $workspace, WorkspaceDirectory $directory, AdminBilling $billing): JsonResponse
    {
        self::requireWorkspace($workspace, $directory);
        $data = $request->validate(['code' => ['required', 'string', 'max:40'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $billing->applyCoupon($workspace, (string) $data['code'], (string) $data['reason']);

        return response()->json(['data' => $billing->show($workspace)]);
    }

    /** The plan catalogue, hidden plans too (owner staff: platform.plans.manage). */
    public function plans(PlanEditor $editor): JsonResponse
    {
        return response()->json(['data' => $editor->list()]);
    }

    /**
     * Changes a plan (step-up, a reason, audited as billing.plan_changed). Only the fields sent change; a change applies
     * to new subscriptions and renewals (PlanEditor).
     */
    public function updatePlan(Request $request, string $plan, PlanEditor $editor): JsonResponse
    {
        $rules = ['reason' => ['required', 'string', 'min:3', 'max:500'],
            'name_en' => ['sometimes', 'string', 'min:1', 'max:60'], 'name_ar' => ['sometimes', 'string', 'min:1', 'max:60'],
            'active' => ['sometimes', 'boolean']];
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
        $reason = (string) $data['reason'];
        unset($data['reason']);
        foreach (['name_en', 'name_ar'] as $name) {
            if (isset($data[$name])) {
                $data[$name] = trim((string) $data[$name]);
                if ($data[$name] === '') {
                    throw Problem::invalid([$name => ['Required.']]);
                }
            }
        }
        /** @var array{name_en?: string, name_ar?: string, monthly_price?: int, included_orders?: int, overage_price?: int, seats?: int, numbers?: int, daily_broadcast_limit?: int, annual_discount_percent?: int, active?: bool, sort_order?: int} $data */
        $editor->update($plan, $data, $reason);
        $updated = array_values(array_filter($editor->list(), fn (array $p): bool => $p['key'] === $plan));

        return response()->json(['data' => $updated[0] ?? throw Problem::notFound()]);
    }

    public function coupons(Coupons $coupons): JsonResponse
    {
        return response()->json(['data' => $coupons->list()]);
    }

    public function createCoupon(Request $request, Coupons $coupons, Plans $plans, PlatformAudit $audit, StaffContext $staff): JsonResponse
    {
        /** @var array{code: string, kind: string, value: int, duration: string, duration_months?: int|null, plans?: list<string>|null, partner?: string|null, expires_at?: string|null, max_uses?: int|null, reason: string} $data */
        $data = $request->validate([
            'code' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'kind' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'integer:strict', 'min:1', $request->input('kind') === 'percent' ? 'max:100' : 'max:100000000'],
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
            ['code' => $coupon['code'], 'kind' => $coupon['kind'], 'value' => $coupon['value'], 'duration' => $coupon['duration'], 'max_uses' => $coupon['max_uses']]);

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
