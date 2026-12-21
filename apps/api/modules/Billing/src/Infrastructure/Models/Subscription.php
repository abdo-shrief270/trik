<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\SubscriptionStatus;

/**
 * A workspace's subscription (one per workspace).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $plan
 * @property array<string, mixed>|null $terms the plan's terms as they were when the current term began (Plans::forSubscription)
 * @property Interval $interval
 * @property SubscriptionStatus $status
 * @property Carbon|null $plan_chosen_at
 * @property Carbon|null $trial_ends_at
 * @property int $trial_included_orders
 * @property int $trial_reminders_sent
 * @property Carbon $anchor_at
 * @property int $cycle
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property Carbon $term_ends_at
 * @property string|null $pending_plan
 * @property Interval|null $pending_interval
 * @property bool $cancel_at_period_end
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $ended_at
 * @property Carbon|null $past_due_since
 * @property Carbon|null $next_retry_at
 * @property int $retries
 * @property string|null $coupon_code
 * @property string|null $coupon_kind
 * @property int|null $coupon_value
 * @property int|null $coupon_cycles_left
 * @property string $currency the currency it is billed in (#147): its terms, invoices, credit and fixed codes
 * @property string|null $coupon_currency a fixed code's currency
 * @property string $overage_mode allow | cap | block (orders past the bundle)
 * @property int|null $overage_cap with cap: the most extra orders a period
 * @property array{period_start: int, used: int, billed: int}|null $overage_carry the setting's last change in a period
 * @property string|null $billing_currency the billing currency pinned (a payment locked it, or the backfill), BillingCurrencies
 * @property string|null $billing_currency_country the workspace's country when it was pinned
 * @property Carbon|null $billing_currency_locked_at the first paid term or paid invoice: a country change no longer moves it
 * @property string|null $billing_currency_override Trik HQ's override (from the next renewal)
 * @property Carbon|null $billing_currency_override_at
 * @property array{kind: string, plan: string, kept: string, currency: string, at: string}|null $renewal_note why the last renewal kept the plan
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Subscription extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'billing_subscriptions';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'terms' => 'array',
            'interval' => Interval::class,
            'pending_interval' => Interval::class,
            'status' => SubscriptionStatus::class,
            'plan_chosen_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'trial_included_orders' => 'integer',
            'trial_reminders_sent' => 'integer',
            'anchor_at' => 'datetime',
            'cycle' => 'integer',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'term_ends_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'cancelled_at' => 'datetime',
            'ended_at' => 'datetime',
            'past_due_since' => 'datetime',
            'next_retry_at' => 'datetime',
            'retries' => 'integer',
            'coupon_value' => 'integer',
            'coupon_cycles_left' => 'integer',
            'overage_cap' => 'integer',
            'overage_carry' => 'array',
            'billing_currency_locked_at' => 'datetime',
            'billing_currency_override_at' => 'datetime',
            'renewal_note' => 'array',
        ];
    }
}
