<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Risk\RiskThreshold;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Domain\OrderGroup;

/**
 * Whether a customer has an open order in a group (OrderGroup), as subqueries the inbox puts in its own list and counts
 * (never a list of ids in PHP). The workspace is named in each one, on top of row-level security.
 */
final class OrderGroups
{
    /** The statuses that still wait for something: neither delivered, refused nor cancelled. */
    public const array OPEN = ['new', 'confirming', 'awaiting_deposit', 'confirmed', 'ready_to_ship', 'shipped'];

    private const array PENDING = ['new', 'confirming', 'awaiting_deposit'];

    public function __construct(private readonly TenantContext $tenant, private readonly RiskThreshold $threshold) {}

    /**
     * One customer's orders in any of these groups, for a correlated `exists`.
     *
     * @param  non-empty-list<OrderGroup>  $groups
     * @param  string  $contactColumn  the outer query's column with the customer's id, table included
     */
    public function ofContact(array $groups, string $contactColumn): Builder
    {
        return DB::table('orders_orders')->selectRaw('1')->where('orders_orders.workspace_id', $this->tenant->require())
            ->whereColumn('orders_orders.contact_id', $contactColumn)
            ->where(function (Builder $q) use ($groups): void {
                foreach (in_array(OrderGroup::Any, $groups, true) ? [OrderGroup::Any] : $groups as $group) { // any open order holds the rest
                    $q->orWhere(fn (Builder $one): Builder => $this->in($one, $group));
                }
            });
    }

    private function in(Builder $q, OrderGroup $group): Builder
    {
        return match ($group) {
            OrderGroup::Any => $q->whereIn('status', self::OPEN),
            OrderGroup::AwaitingConfirmation => $q->whereIn('status', ['new', 'confirming']),
            OrderGroup::AwaitingDeposit => $q->where('status', 'awaiting_deposit'),
            OrderGroup::HighRisk => $q->whereIn('status', self::PENDING)->where('risk_score', '>=', $this->threshold->high()),
            OrderGroup::NoReply => $q->whereIn('status', self::PENDING)->whereNotNull('needs_call_at')->where('needs_call_reason', 'no_reply'),
            OrderGroup::DeliveryIssue => $q->where('status', 'shipped')->where('delivery_status', 'failed_attempt'),
        };
    }

    /** The ids of a customer's orders (their payments, in the conversation). */
    public function idsForContact(string $contactId): Builder
    {
        return DB::table('orders_orders')->select('id')->where('workspace_id', $this->tenant->require())->where('contact_id', $contactId);
    }
}
