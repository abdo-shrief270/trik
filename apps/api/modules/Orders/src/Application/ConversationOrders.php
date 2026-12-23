<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Features\Features;
use App\Support\Risk\RiskThreshold;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Orders\Domain\RiskBand;

/**
 * The order shown on a conversation's row in the inbox (W1): the customer's most relevant open order. One that needs
 * someone (waiting for the customer or a deposit, or a failed delivery) comes before one on its way; then the newest.
 * One indexed query for the page (orders_orders_contact_idx), never one per row.
 */
final class ConversationOrders
{
    public function __construct(private readonly TenantContext $tenant, private readonly RiskThreshold $threshold) {}

    /** May the current person see orders in the inbox? */
    public function visible(): bool
    {
        return Features::enabled('orders', $this->tenant->id()) && Gate::allows('orders.orders.view');
    }

    public function riskVisible(): bool
    {
        return Features::enabled('risk', $this->tenant->id());
    }

    /**
     * @param  list<string>  $contactIds
     * @return array<string, array<string, mixed>> contact id => the order; customers without an open order are left out
     */
    public function forContacts(array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }

        $open = "'".implode("', '", OrderGroups::OPEN)."'";
        $rows = DB::select(<<<SQL
            select distinct on (contact_id) contact_id, id, number, status, delivery_status, deposit_status, deposit_due, currency, courier, risk_score,
                   needs_call_at is not null as needs_call, needs_call_reason, held_at is not null as held
              from orders_orders
             where workspace_id = ?::uuid and contact_id = any(?::uuid[]) and status in ({$open})
             order by contact_id, case when status in ('new', 'confirming', 'awaiting_deposit') or (status = 'shipped' and delivery_status = 'failed_attempt') then 0 else 1 end,
                      placed_at desc, id desc
            SQL, [$this->tenant->require(), '{'.implode(',', array_values(array_unique($contactIds))).'}']);

        $risk = $this->riskVisible();
        $high = null; // read only when an order of the page has a score
        $out = [];
        foreach ($rows as $row) {
            $r = get_object_vars($row);
            $score = $r['risk_score'] === null ? null : (int) $r['risk_score'];
            $out[(string) $r['contact_id']] = [
                'id' => (string) $r['id'],
                'number' => (string) $r['number'],
                'status' => (string) $r['status'],
                'delivery_status' => $r['delivery_status'],
                'courier' => $r['courier'],
                'deposit' => $r['deposit_status'] === null ? null : ['status' => (string) $r['deposit_status'], 'due' => ['amount' => (int) $r['deposit_due'], 'currency' => trim((string) $r['currency'])]],
                'needs_deposit' => $r['deposit_status'] === 'requested',
                'needs_call' => (bool) $r['needs_call'] ? ($r['needs_call_reason'] ?? 'needs_call') : null,
                'on_hold' => (bool) $r['held'],
                'risk' => $risk && $score !== null ? ['score' => $score, 'band' => RiskBand::of($score, $high ??= $this->threshold->high())?->value] : null,
            ];
        }

        return $out;
    }
}
