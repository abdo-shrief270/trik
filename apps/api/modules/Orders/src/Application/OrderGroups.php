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
                    $q->orWhereRaw(...$this->is($group));
                }
            });
    }

    /** The open orders: whose each is (`contact_id`), and a yes or no per group (orders_orders_list_idx). */
    public function open(): Builder
    {
        $q = DB::table('orders_orders')->where('orders_orders.workspace_id', $this->tenant->require())->whereIn('status', self::OPEN)->select('contact_id');
        foreach (OrderGroup::cases() as $group) {
            [$sql, $bindings] = $this->is($group);
            $q->selectRaw("{$sql} as \"{$group->value}\"", $bindings);
        }

        return $q;
    }

    /** @return array{0: literal-string, 1: list<int>} the group's condition on an order, and its bindings */
    private function is(OrderGroup $group): array
    {
        return match ($group) {
            OrderGroup::Any => ["status in ('".implode("', '", self::OPEN)."')", []],
            OrderGroup::AwaitingConfirmation => ["status in ('new', 'confirming')", []],
            OrderGroup::AwaitingDeposit => ["status = 'awaiting_deposit'", []],
            OrderGroup::HighRisk => ["(status in ('".implode("', '", self::PENDING)."') and risk_score >= ?)", [$this->threshold->high()]],
            OrderGroup::NoReply => ["(status in ('".implode("', '", self::PENDING)."') and needs_call_at is not null and needs_call_reason = 'no_reply')", []],
            OrderGroup::DeliveryIssue => ["(status = 'shipped' and delivery_status = 'failed_attempt')", []],
        };
    }

    /** The ids of a customer's orders (their payments, in the conversation). */
    public function idsForContact(string $contactId): Builder
    {
        return DB::table('orders_orders')->select('id')->where('workspace_id', $this->tenant->require())->where('contact_id', $contactId);
    }
}
