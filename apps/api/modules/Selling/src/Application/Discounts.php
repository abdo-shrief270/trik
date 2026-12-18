<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Http\Problem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Selling\Domain\DiscountKind;
use Modules\Selling\Infrastructure\Models\Discount;

/**
 * Discounts (#216): coupons (a code the customer gives) and automatic discounts (no code: the best one that applies
 * is taken when no code is given). Limits: a date window, a minimum subtotal, a total number of uses and a number per
 * customer. One discount per order.
 *
 * Checked twice: when the cart is priced (to show the customer) and again at checkout with the discount's row locked,
 * so two customers can never both take the last use (the use is counted and the redemption written in the checkout's
 * transaction). A cancelled order gives its use back (`release`).
 */
final class Discounts
{
    public const MAX_DISCOUNTS = 500;

    /** @return array<string, list<mixed>> */
    public static function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'code' => ['sometimes', 'nullable', 'string', 'min:3', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => [$req, 'string', 'min:1', 'max:80'],
            'kind' => [$req, Rule::enum(DiscountKind::class)],
            'value' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'max_discount' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'min_subtotal' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'usage_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000000'],
            'per_customer_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, ?string $actorId): Discount
    {
        if (Discount::query()->whereNull('archived_at')->count() >= self::MAX_DISCOUNTS) {
            throw Problem::conflict('discount-limit', 'A workspace has at most '.self::MAX_DISCOUNTS.' discounts.');
        }

        return $this->save(new Discount(['created_by' => $actorId]), $data);
    }

    /** @param array<string, mixed> $data */
    public function update(string $id, array $data): Discount
    {
        $discount = Discount::query()->whereNull('archived_at')->findOrFail($id);
        if ($discount->used_count > 0 && (array_key_exists('kind', $data) || array_key_exists('code', $data))) {
            throw Problem::conflict('discount-used', 'This discount was already used: its code and kind can\'t change. Archive it and create another.');
        }

        return $this->save($discount, $data);
    }

    /** Removed; a discount orders already used is archived instead (its redemptions stay). */
    public function delete(string $id): void
    {
        $discount = Discount::query()->whereNull('archived_at')->findOrFail($id);
        if ($discount->used_count > 0 || DB::table('selling_discount_redemptions')->where('discount_id', $id)->exists()) {
            $discount->forceFill(['active' => false, 'archived_at' => now()])->save();

            return;
        }
        $discount->delete();
    }

    /**
     * The discount this cart gets: the coupon given (or why it doesn't apply), else the best automatic one.
     *
     * @return array{discount: Discount|null, amount: int, free_shipping: bool, error: string|null}
     */
    public function evaluate(?string $code, int $subtotal, string $contactId, int $shippingFee): array
    {
        if ($code !== null && trim($code) !== '') {
            $discount = Discount::query()->whereNull('archived_at')->whereRaw('upper(code) = ?', [Str::upper(trim($code))])->first();
            if ($discount === null) {
                return ['discount' => null, 'amount' => 0, 'free_shipping' => false, 'error' => 'discount-not-found'];
            }
            $error = $this->whyNot($discount, $subtotal, $contactId);

            return $error !== null
                ? ['discount' => $discount, 'amount' => 0, 'free_shipping' => false, 'error' => $error]
                : ['discount' => $discount, ...self::value($discount, $subtotal), 'error' => null];
        }

        $best = null;
        $bestValue = -1;
        foreach (Discount::query()->whereNull('code')->whereNull('archived_at')->where('active', true)->orderBy('created_at')->limit(50)->get() as $d) {
            if ($this->whyNot($d, $subtotal, $contactId) !== null) {
                continue;
            }
            $v = self::value($d, $subtotal);
            $worth = $v['amount'] + ($v['free_shipping'] ? $shippingFee : 0);
            if ($worth > $bestValue) {
                $best = $d;
                $bestValue = $worth;
            }
        }

        return $best === null
            ? ['discount' => null, 'amount' => 0, 'free_shipping' => false, 'error' => null]
            : ['discount' => $best, ...self::value($best, $subtotal), 'error' => null];
    }

    /**
     * At checkout, inside its transaction: the discount locked, checked again, its use counted and the redemption written.
     *
     * @throws Problem 409 `discount-unavailable` (with the reason) when it no longer applies
     */
    public function redeem(string $discountId, string $orderId, string $contactId, int $subtotal, int $amount): void
    {
        /** @var Discount $discount */
        $discount = Discount::query()->whereKey($discountId)->lockForUpdate()->firstOrFail();
        $error = $this->whyNot($discount, $subtotal, $contactId);
        if ($error !== null) {
            throw Problem::make(409, 'discount-unavailable', 'This discount can no longer be used: '.$error.'.', ['reason' => $error]);
        }
        $discount->used_count++;
        $discount->save();
        DB::table('selling_discount_redemptions')->insert([
            'id' => (string) Str::uuid7(), 'workspace_id' => $discount->workspace_id, 'discount_id' => $discount->id, 'order_id' => $orderId,
            'contact_id' => $contactId, 'amount' => $amount, 'created_at' => now(),
        ]);
    }

    /** An order was cancelled: its discount use is given back (once). */
    public function release(string $orderId): void
    {
        foreach (DB::table('selling_discount_redemptions')->where('order_id', $orderId)->get(['id', 'discount_id']) as $r) {
            if (DB::table('selling_discount_redemptions')->where('id', $r->id)->delete() === 1) {
                DB::table('selling_discounts')->where('id', $r->discount_id)->where('used_count', '>', 0)->decrement('used_count');
            }
        }
    }

    /** @return array<string, mixed> */
    public static function present(Discount $d): array
    {
        return [
            'id' => $d->id, 'code' => $d->code, 'name' => $d->name, 'kind' => $d->kind->value, 'value' => $d->value,
            'max_discount' => $d->max_discount, 'min_subtotal' => $d->min_subtotal, 'usage_limit' => $d->usage_limit,
            'per_customer_limit' => $d->per_customer_limit, 'used_count' => $d->used_count, 'automatic' => $d->code === null,
            'starts_at' => $d->starts_at?->toIso8601String(), 'ends_at' => $d->ends_at?->toIso8601String(), 'active' => $d->active,
            'archived' => $d->archived_at !== null, 'created_at' => $d->created_at->toIso8601String(), 'updated_at' => $d->updated_at->toIso8601String(),
        ];
    }

    /** Why this discount doesn't apply now (a stable code), or null when it does. */
    private function whyNot(Discount $d, int $subtotal, string $contactId): ?string
    {
        $now = now();

        return match (true) {
            ! $d->active || $d->archived_at !== null => 'discount-inactive',
            $d->starts_at !== null && $now->lt($d->starts_at) => 'discount-not-started',
            $d->ends_at !== null && $now->gte($d->ends_at) => 'discount-expired',
            $subtotal < $d->min_subtotal => 'discount-minimum-not-met',
            $d->usage_limit !== null && $d->used_count >= $d->usage_limit => 'discount-used-up',
            $d->per_customer_limit !== null && DB::table('selling_discount_redemptions')->where('discount_id', $d->id)->where('contact_id', $contactId)->count() >= $d->per_customer_limit => 'discount-customer-limit',
            default => null,
        };
    }

    /** @return array{amount: int, free_shipping: bool} */
    private static function value(Discount $d, int $subtotal): array
    {
        return ['amount' => $d->kind->amount($d->value, $d->max_discount, $subtotal), 'free_shipping' => $d->kind === DiscountKind::FreeShipping];
    }

    /** @param array<string, mixed> $data */
    private function save(Discount $discount, array $data): Discount
    {
        foreach (['name', 'kind', 'value', 'max_discount', 'min_subtotal', 'usage_limit', 'per_customer_limit', 'active'] as $field) {
            if (array_key_exists($field, $data)) {
                $discount->{$field} = $data[$field];
            }
        }
        foreach (['starts_at', 'ends_at'] as $field) {
            if (array_key_exists($field, $data)) {
                $discount->{$field} = $data[$field] === null ? null : Carbon::parse((string) $data[$field])->utc();
            }
        }
        if (array_key_exists('code', $data)) {
            $discount->code = is_string($data['code']) && trim($data['code']) !== '' ? Str::upper(trim($data['code'])) : null;
        }
        $discount->value ??= 0;
        if ($discount->kind === DiscountKind::Percent && ($discount->value < 1 || $discount->value > 100)) {
            throw Problem::invalid(['value' => ['A percentage is 1 to 100.']]);
        }
        if ($discount->kind === DiscountKind::Fixed && $discount->value < 1) {
            throw Problem::invalid(['value' => ['A fixed discount needs an amount.']]);
        }
        if ($discount->starts_at !== null && $discount->ends_at !== null && $discount->ends_at->lte($discount->starts_at)) {
            throw Problem::invalid(['ends_at' => ['The end must be after the start.']]);
        }
        if ($discount->usage_limit !== null && $discount->used_count > $discount->usage_limit) {
            throw Problem::invalid(['usage_limit' => ['It was already used more times than that.']]);
        }
        try {
            DB::transaction(fn () => $discount->save());
        } catch (UniqueConstraintViolationException) {
            throw Problem::invalid(['code' => ['Another discount already has this code.']]);
        }

        return $discount;
    }
}
