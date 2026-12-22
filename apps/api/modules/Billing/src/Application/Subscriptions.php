<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Billing\Domain\Access;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\InvoiceKind;
use Modules\Billing\Domain\InvoiceStatus;
use Modules\Billing\Domain\SubscriptionStatus;
use Modules\Billing\Infrastructure\Models\Invoice;
use Modules\Billing\Infrastructure\Models\PaymentMethod;
use Modules\Billing\Infrastructure\Models\Subscription;

/**
 * A workspace's subscription (inside the workspace). Every workspace has one from its first billing read or the
 * cycle's next run: a trial (#150) of `billing.trial.plan` for `billing.trial.days`, with `billing.trial.included_orders`.
 * The trial starts when the workspace was created if that was within a day (new sign-ups), else now (workspaces that
 * existed before billing was turned on get a whole trial).
 *
 * Every write to the row goes through save() here or in ChangePlan / BillingCycle, inside a transaction that holds
 * the row (lock()), and bumps the access cache (AccessCache::invalidate).
 */
final class Subscriptions
{
    public function __construct(private readonly TenantContext $tenant, private readonly Plans $plans) {}

    public function current(): ?Subscription
    {
        return Subscription::query()->first();
    }

    /** The subscription, started as a trial if there is none yet. */
    public function ensure(): Subscription
    {
        $existing = $this->current();
        if ($existing !== null) {
            return $existing;
        }
        $workspaceId = $this->tenant->require();
        $created = Catalog::table('workspaces')->where('id', $workspaceId)->value('created_at');
        $now = CarbonImmutable::now();
        $start = $created !== null && CarbonImmutable::parse((string) $created)->greaterThan($now->subDay()) ? CarbonImmutable::parse((string) $created) : $now;
        $ends = $start->addDays(max(1, (int) config('billing.trial.days', 14)));

        // billed in the workspace's billing currency (#147); the trial's terms in it where the trial plan is sold in it
        $currency = $this->plans->billingCurrency($workspaceId);
        $trial = $this->plans->get($this->plans->trialPlan());
        $terms = ($trial->in($currency) ?? $trial->in('EGP') ?? $trial)->terms();

        DB::transaction(function () use ($workspaceId, $start, $ends, $currency, $terms): void {
            // Trik HQ's override set before there was a subscription (#591 follow-up) moves onto the row; the advisory
            // lock keeps an override being set right now from being left behind
            BillingCurrencies::lockStart($workspaceId);
            $pending = BillingCurrencies::pending($workspaceId, true);
            $inserted = DB::table('billing_subscriptions')->insertOrIgnore([
                'billing_currency_override' => $pending['billing_currency_override'] ?? null,
                'billing_currency_override_at' => $pending['billing_currency_override_at'] ?? null,
                'id' => (string) Str::uuid7(),
                'workspace_id' => $workspaceId,
                'plan' => $this->plans->trialPlan(),
                'currency' => $currency,
                'terms' => json_encode($terms, JSON_THROW_ON_ERROR),
                'interval' => Interval::Month->value,
                'status' => SubscriptionStatus::Trialing->value,
                'trial_ends_at' => $ends,
                'trial_included_orders' => max(0, (int) config('billing.trial.included_orders', 0)),
                'anchor_at' => $start,
                'cycle' => 0,
                'period_start' => $start,
                'period_end' => $ends,
                'term_ends_at' => $ends,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted > 0) {
                DB::table('billing_currency_overrides')->where('workspace_id', $workspaceId)->delete();
                AccessCache::invalidate($workspaceId);
            }
        });

        return $this->current() ?? throw new \LogicException('The subscription was just created.');
    }

    /** The row, locked for the rest of the transaction. */
    public function lock(): Subscription
    {
        $this->ensure();

        return Subscription::query()->lockForUpdate()->firstOrFail();
    }

    public function save(Subscription $sub): void
    {
        // a paid term locks the billing currency (#147): a later country change no longer moves it
        app(BillingCurrencies::class)->lockIfPaid($sub);
        $sub->save();
        AccessCache::invalidate($sub->workspace_id);
    }

    /** The end of monthly usage period number $cycle counted from the anchor (day of month kept where it exists). */
    public static function periodEnd(Subscription $sub, int $cycle): CarbonImmutable
    {
        return CarbonImmutable::parse($sub->anchor_at)->addMonthsNoOverflow($cycle + 1);
    }

    /**
     * When the running term began. Terms end on the anchor's day (`anchor_at` + whole months, no overflow), so the start
     * is counted from the anchor too, never as "the end minus a month": anchored on the 31st, the term that ends on
     * 28 February began on 31 January, not on the 28th (follow-up 2026-12-22, proration on 29th–31st anchors).
     */
    public static function termStart(Subscription $sub): CarbonImmutable
    {
        $end = CarbonImmutable::parse($sub->term_ends_at);
        $length = $sub->interval === Interval::Year ? 12 : 1;
        $anchorAt = $sub->getAttribute('anchor_at');
        if ($anchorAt instanceof \DateTimeInterface) {
            $anchor = CarbonImmutable::parse($anchorAt);
            $months = (int) $anchor->diffInMonths($end, true);
            for ($m = max(0, $months - 1); $m <= $months + 1; $m++) {
                if ($anchor->addMonthsNoOverflow($m)->equalTo($end)) {
                    return $anchor->addMonthsNoOverflow(max(0, $m - $length));
                }
            }
        }

        return $end->subMonthsNoOverflow($length);
    }

    /**
     * Starts a paid term now (a plan chosen after the trial, after cancelling, or paid early during the trial): the
     * anchor moves to now, the first usage period and term begin, under the plan's terms as they are now, in the
     * currency the start invoice was issued in.
     */
    public function startTerm(Subscription $sub, string $plan, Interval $interval, CarbonImmutable $at, ?string $currency = null): void
    {
        $this->plans->snapshot($sub, $plan, $currency);
        $sub->forceFill([
            'interval' => $interval, 'status' => SubscriptionStatus::Active, 'plan_chosen_at' => $sub->plan_chosen_at ?? $at,
            'trial_ends_at' => $sub->status === SubscriptionStatus::Trialing ? $at : $sub->trial_ends_at,
            'anchor_at' => $at, 'cycle' => 0, 'period_start' => $at, 'period_end' => $at->addMonthNoOverflow(), 'term_ends_at' => $interval->after($at),
            'pending_plan' => null, 'pending_interval' => null, 'cancel_at_period_end' => false, 'cancelled_at' => null, 'ended_at' => null,
            'past_due_since' => null, 'next_retry_at' => null, 'retries' => 0,
        ]);
        $this->save($sub);
    }

    /** An invoice was paid (in the payment's transaction). */
    public function invoicePaid(Invoice $invoice): void
    {
        $sub = $this->lock();
        if ($invoice->kind === InvoiceKind::Start) {
            $this->startTerm($sub, $invoice->plan, $invoice->interval, CarbonImmutable::now(), $invoice->currency);

            return;
        }
        if ($sub->status === SubscriptionStatus::PastDue && ! Invoice::query()->where('status', InvoiceStatus::Open)->whereKeyNot($invoice->id)->exists()) {
            $sub->forceFill(['status' => SubscriptionStatus::Active, 'past_due_since' => null, 'next_retry_at' => null, 'retries' => 0]);
        }
        // any paid invoice locks the billing currency (#147)
        app(BillingCurrencies::class)->lockIfPaid($sub, true);
        if ($sub->isDirty()) {
            $this->save($sub);
        }
    }

    /** A charge for an invoice failed (in the payment's transaction): dunning starts, unless it already runs. */
    public function paymentFailed(Invoice $invoice): void
    {
        if ($invoice->kind === InvoiceKind::Start) {
            return; // choosing a plan again: nothing changes until it is paid
        }
        $sub = $this->lock();
        if ($sub->status === SubscriptionStatus::Active) {
            $this->pastDue($sub, CarbonImmutable::now());
        }
    }

    /** past_due from $since, first retry after the first `billing.dunning.retry_days`. */
    public function pastDue(Subscription $sub, CarbonImmutable $since): void
    {
        $retries = array_values(array_map('intval', (array) config('billing.dunning.retry_days', [])));
        $sub->forceFill(['status' => SubscriptionStatus::PastDue, 'past_due_since' => $since, 'retries' => 0,
            'next_retry_at' => isset($retries[0]) ? $since->addDays($retries[0]) : null]);
        $this->save($sub);
    }

    /**
     * @param  array{currency: string, source: string}|null  $billing  the billing currency when the caller has it (HQ)
     * @return array<string, mixed>
     */
    public function present(Subscription $sub, Credits $credits, Invoices $invoices, ?array $billing = null): array
    {
        $now = CarbonImmutable::now();
        $grace = (int) config('billing.dunning.grace_days', 7);
        $since = self::immutable($sub->past_due_since);
        $restriction = Access::restriction($sub->status, self::immutable($sub->trial_ends_at), $since, $grace, $now);
        $open = $invoices->oldestOpen();
        $method = PaymentMethod::query()->orderByDesc('is_default')->orderByDesc('created_at')->first();
        $trialing = $sub->status === SubscriptionStatus::Trialing;
        // from the row in hand: the subscription is not read again (#591 follow-up)
        $billing ??= app(BillingCurrencies::class)->describeSubscription($sub);

        return [
            'status' => $sub->status->value,
            'plan' => $this->plans->present($this->plans->forSubscription($sub)),
            'interval' => $sub->interval->value,
            'plan_chosen' => $sub->plan_chosen_at !== null,
            'currency' => Plans::subscriptionCurrency($sub),
            // the currency the next term is billed in (#147): the country's, the one a payment locked, or Trik HQ's
            'billing_currency' => ['currency' => $billing['currency'], 'source' => $billing['source']],
            // why the last renewal didn't apply the pending change (a plan not sold in the billing currency), until the next choice
            'renewal_note' => is_array($sub->renewal_note) ? $sub->renewal_note : null,
            'overage' => ['mode' => $sub->overage_mode, 'cap' => $sub->overage_cap],
            'access' => [
                'state' => $restriction === null ? 'full' : 'limited',
                'reason' => $restriction,
                'grace_ends_at' => $sub->status === SubscriptionStatus::PastDue ? Access::graceEndsAt($since, $grace)?->toIso8601String() : null,
            ],
            'trial' => $trialing && $sub->trial_ends_at !== null ? [
                'ends_at' => $sub->trial_ends_at->toIso8601String(),
                'included_orders' => $sub->trial_included_orders,
                'days_left' => max(0, (int) ceil($now->diffInSeconds($sub->trial_ends_at, false) / 86400)),
            ] : null,
            'period' => ['start' => $sub->period_start->toIso8601String(), 'end' => $sub->period_end->toIso8601String()],
            'term_ends_at' => $sub->term_ends_at->toIso8601String(),
            'cancel_at_period_end' => $sub->cancel_at_period_end,
            'cancelled_at' => $sub->cancelled_at?->toIso8601String(),
            'ended_at' => $sub->ended_at?->toIso8601String(),
            'past_due_since' => $sub->past_due_since?->toIso8601String(),
            'pending_change' => $sub->pending_plan !== null || $sub->pending_interval !== null ? [
                'plan' => $sub->pending_plan ?? $sub->plan,
                'interval' => ($sub->pending_interval ?? $sub->interval)->value,
                'at' => $sub->term_ends_at->toIso8601String(),
            ] : null,
            'coupon' => $sub->coupon_code !== null ? [
                'code' => $sub->coupon_code, 'kind' => $sub->coupon_kind, 'value' => $sub->coupon_value, 'invoices_left' => $sub->coupon_cycles_left,
                'currency' => $sub->coupon_kind === 'fixed' ? ($sub->coupon_currency ?? 'EGP') : null,
            ] : null,
            'credit_balance' => $credits->balance(Plans::subscriptionCurrency($sub)),
            'open_invoice' => $open === null ? null : ['id' => $open->id, 'number' => $open->number, 'amount_due' => $open->amount_due, 'due_at' => $open->due_at->toIso8601String()],
            'payment_method' => $method === null ? null : ['id' => $method->id, 'gateway' => $method->gateway, 'brand' => $method->brand, 'last4' => $method->last4, 'expires' => $method->expires],
        ];
    }

    /**
     * The overage setting as a cap on billed extra orders (#147): null (allow, every extra order billed), N (cap: at most
     * N extra orders a period, then new confirmations stop) or 0 (block: none; new confirmations stop at the bundle).
     */
    public static function overageCap(Subscription $sub): ?int
    {
        return match ($sub->overage_mode) {
            'cap' => max(0, (int) $sub->overage_cap),
            'block' => 0,
            default => null,
        };
    }

    /**
     * The overage setting's last change in the current period (#147, ChangePlan::setOverage): the orders counted and the
     * extra orders billable then; null when it didn't change in this period (a carry from an earlier period is stale).
     *
     * @return array{used: int, billed: int}|null
     */
    public static function overageCarry(Subscription $sub): ?array
    {
        return self::carryOf($sub->getAttribute('overage_carry'), $sub->period_start === null ? null : CarbonImmutable::parse($sub->period_start));
    }

    /** @return array{used: int, billed: int}|null */
    public static function carryOf(mixed $carry, ?CarbonImmutable $periodStart): ?array
    {
        if (is_string($carry)) {
            $carry = json_decode($carry, true);
        }
        if (! is_array($carry) || $periodStart === null || ! is_int($carry['period_start'] ?? null) || $carry['period_start'] !== $periodStart->getTimestamp()) {
            return null;
        }

        return ['used' => max(0, (int) ($carry['used'] ?? 0)), 'billed' => max(0, (int) ($carry['billed'] ?? 0))];
    }

    public static function immutable(?Carbon $at): ?CarbonImmutable
    {
        return $at?->toImmutable();
    }
}
