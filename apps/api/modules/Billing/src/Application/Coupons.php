<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Str;
use Modules\Billing\Domain\Discount;
use Modules\Billing\Infrastructure\Models\Coupon;

/**
 * Partner and promotion codes (#292), created by staff in Trik HQ, on the catalog. A code gives a percent or a fixed
 * amount off the plan's price (never the overage) on the next invoice (`once`), on the next N plan invoices
 * (`repeating`, N = `duration_months`), or on every one (`forever`). It may expire, be limited to some plans and to a
 * number of uses; a workspace uses a code once. A fixed amount has a currency (#147) and is only redeemed by a
 * subscription billed in it (`wrong_currency`); a percent code works in any currency. Redeeming locks the code's row: the last use can't be taken twice.
 * The redemption is committed on the catalog before the subscription (on the shard) takes the terms; no transaction
 * spans both, so the caller gives the use back (release()) when its own transaction fails.
 */
final class Coupons
{
    public function __construct(private readonly Plans $plans) {}

    public static function normalise(string $code): string
    {
        return Str::upper(trim($code));
    }

    /**
     * Takes one use of the code for the workspace (billed in $currency) and returns its terms.
     *
     * @throws Problem 422 coupon-invalid
     */
    public function redeem(string $code, string $planKey, string $workspaceId, string $currency): Discount
    {
        $code = self::normalise($code);

        return Catalog::transaction(function () use ($code, $planKey, $workspaceId, $currency): Discount {
            $coupon = Coupon::query()->where('code', $code)->lockForUpdate()->first();
            if ($coupon === null || ! $coupon->active) {
                throw self::invalid('unknown');
            }
            $why = match (true) {
                $coupon->expires_at !== null && $coupon->expires_at->isPast() => 'expired',
                $coupon->max_uses !== null && $coupon->used_count >= $coupon->max_uses => 'used_up',
                ($misfit = self::misfit($coupon, $planKey, $currency)) !== null => $misfit,
                Catalog::table('billing_coupon_redemptions')->where('coupon_id', $coupon->id)->where('workspace_id', $workspaceId)->exists() => 'already_used',
                default => null,
            };
            if ($why !== null) {
                throw self::invalid($why);
            }

            Catalog::table('billing_coupon_redemptions')->insert(['id' => (string) Str::uuid7(), 'coupon_id' => $coupon->id, 'workspace_id' => $workspaceId, 'redeemed_at' => now()]);
            $coupon->increment('used_count');

            return new Discount($coupon->kind === 'fixed' ? 'fixed' : 'percent', $coupon->value, match ($coupon->duration) {
                'once' => 1,
                'repeating' => max(1, (int) $coupon->duration_months),
                default => null,
            }, $coupon->kind === 'fixed' ? ($coupon->currency ?? 'EGP') : null);
        });
    }

    /** Why the code can't be used for the plan in the currency, whoever asks. */
    private static function misfit(Coupon $coupon, string $planKey, string $currency): ?string
    {
        return match (true) {
            $coupon->plans !== null && $coupon->plans !== [] && ! in_array($planKey, $coupon->plans, true) => 'not_for_plan',
            $coupon->kind === 'fixed' && ($coupon->currency ?? 'EGP') !== $currency => 'wrong_currency',
            default => null,
        };
    }

    /**
     * A code this workspace has redeemed already (it is on a checkout that was left), typed again for a plan.
     *
     * @throws Problem 422 coupon-invalid when it can't be used for that plan
     */
    public function checkAgain(string $code, string $planKey, string $currency): void
    {
        $coupon = Coupon::query()->where('code', self::normalise($code))->first();
        $why = $coupon === null ? 'unknown' : self::misfit($coupon, $planKey, $currency);
        if ($why !== null) {
            throw self::invalid($why);
        }
    }

    /** Is the plan one the code is for? */
    public function isFor(string $code, string $planKey): bool
    {
        $plans = Coupon::query()->where('code', $code)->first()?->plans;

        return $plans === null || $plans === [] || in_array($planKey, $plans, true);
    }

    /** Gives back a use taken by redeem() whose plan change then failed, or that no bill ever used (the code can be used again). */
    public function release(string $code, string $workspaceId): void
    {
        $code = self::normalise($code);
        Catalog::transaction(function () use ($code, $workspaceId): void {
            $coupon = Coupon::query()->where('code', $code)->lockForUpdate()->first();
            if ($coupon === null) {
                return;
            }
            $deleted = Catalog::table('billing_coupon_redemptions')->where('coupon_id', $coupon->id)->where('workspace_id', $workspaceId)->delete();
            if ($deleted > 0 && $coupon->used_count > 0) {
                $coupon->decrement('used_count');
            }
        });
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return array_values(Coupon::query()->orderByDesc('created_at')->limit(500)->get()->map(fn (Coupon $c): array => $this->present($c))->all());
    }

    private static function invalid(string $reason): Problem
    {
        return Problem::unprocessable('coupon-invalid', 'This code can\'t be used.', ['reason' => $reason]);
    }

    /**
     * @param  array{code: string, kind: string, value: int, currency?: string|null, duration: string, duration_months?: int|null, plans?: list<string>|null, partner?: string|null, expires_at?: string|null, max_uses?: int|null}  $data
     * @return array<string, mixed>
     */
    public function create(array $data, ?string $staffId): array
    {
        $code = self::normalise($data['code']);
        if (Coupon::query()->where('code', $code)->exists()) {
            throw Problem::invalid(['code' => ['This code exists already.']]);
        }
        foreach ($data['plans'] ?? [] as $plan) {
            if ($this->plans->find($plan) === null) {
                throw Problem::invalid(['plans' => ["Unknown plan {$plan}."]]);
            }
        }

        $coupon = Coupon::query()->create([
            'code' => $code,
            'kind' => $data['kind'],
            'value' => $data['value'],
            // a fixed amount is in one currency (EGP when HQ doesn't say, as before #147); a percent in none
            'currency' => $data['kind'] === 'fixed' ? strtoupper((string) ($data['currency'] ?? 'EGP')) : null,
            'duration' => $data['duration'],
            'duration_months' => $data['duration'] === 'repeating' ? ($data['duration_months'] ?? 1) : null,
            'plans' => ($data['plans'] ?? []) === [] ? null : array_values($data['plans'] ?? []),
            'partner' => $data['partner'] ?? null,
            'expires_at' => $data['expires_at'] ?? null,
            'max_uses' => $data['max_uses'] ?? null,
            'created_by' => $staffId,
        ]);

        return $this->present($coupon->refresh());
    }

    /** @return array<string, mixed>|null */
    public function deactivate(string $id): ?array
    {
        $coupon = Str::isUuid($id) ? Coupon::query()->find($id) : null;
        if ($coupon === null) {
            return null;
        }
        $coupon->update(['active' => false]);

        return $this->present($coupon);
    }

    /** @return array<string, mixed> */
    public function present(Coupon $c): array
    {
        return [
            'id' => $c->id,
            'code' => $c->code,
            'kind' => $c->kind,
            'value' => $c->value,
            'currency' => $c->kind === 'fixed' ? ($c->currency ?? 'EGP') : null,
            'duration' => $c->duration,
            'duration_months' => $c->duration_months,
            'plans' => $c->plans,
            'partner' => $c->partner,
            'expires_at' => $c->expires_at?->toIso8601String(),
            'max_uses' => $c->max_uses,
            'used_count' => $c->used_count,
            'active' => $c->active,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }
}
