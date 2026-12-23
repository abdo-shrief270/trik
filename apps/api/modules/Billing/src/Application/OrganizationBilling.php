<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Domain\Access;
use Modules\Billing\Domain\SubscriptionStatus;
use Modules\Billing\Infrastructure\Models\Invoice;

/**
 * The organization's billing page (#371, ADR 0012): every workspace's plan, status, this month's usage and what is
 * due, and the invoices of all of them. Plans stay per workspace. For organization owners and the `billing` role,
 * who may belong to none of the workspaces: they read billing tables only (never customer data), through the
 * read-only context over the organization's workspaces (row-level security still filters every row; writes are refused).
 */
final class OrganizationBilling
{
    public function __construct(private readonly TenantContext $tenant, private readonly Plans $plans, private readonly Invoices $invoices) {}

    /** @return array<string, string> id => name, oldest first (by id within a second: created_at has no fraction) */
    public function workspaces(string $organizationId): array
    {
        /** @var array<string, string> */
        return Catalog::table('workspaces')->where('organization_id', $organizationId)->where('sandbox', false)->orderBy('created_at')->orderBy('id')->pluck('name', 'id')->all();
    }

    /** @return list<array<string, mixed>> */
    public function summary(string $organizationId): array
    {
        $names = $this->workspaces($organizationId);
        if ($names === []) {
            return [];
        }
        $grace = (int) config('billing.dunning.grace_days', 7);
        $now = CarbonImmutable::now();

        return $this->tenant->runReadOnly(array_keys($names), function () use ($names, $grace, $now): array {
            $subs = DB::table('billing_subscriptions as s')
                ->leftJoin('billing_usage as u', fn ($j) => $j->on('u.workspace_id', '=', 's.workspace_id')->on('u.counted_at', '>=', 's.period_start')->on('u.counted_at', '<', 's.period_end'))
                ->groupBy('s.id')
                ->get(['s.*', DB::raw('count(u.order_id) as used')])->keyBy('workspace_id');
            // per currency: an open invoice in another currency (a renewal changed it) is never added to the subscription's (#147)
            $due = [];
            foreach (DB::table('billing_invoices')->where('status', 'open')->groupBy('workspace_id', 'currency')->selectRaw('workspace_id, currency, sum(amount_due) as due')->get() as $row) {
                $due[(string) $row->workspace_id][trim((string) $row->currency)] = (int) $row->due;
            }

            $out = [];
            foreach ($names as $id => $name) {
                $s = $subs[$id] ?? null;
                $status = $s !== null ? SubscriptionStatus::from((string) $s->status) : null;
                $restriction = $status === null ? null : Access::restriction($status,
                    $s->trial_ends_at !== null ? CarbonImmutable::parse((string) $s->trial_ends_at) : null,
                    $s->past_due_since !== null ? CarbonImmutable::parse((string) $s->past_due_since) : null, $grace, $now);
                $plan = $s !== null ? $this->plans->fromRow((string) $s->plan, $s->terms ?? null) : null;
                $currency = $s !== null && is_string($s->currency ?? null) ? trim($s->currency) : 'EGP';
                $out[] = [
                    'workspace' => ['id' => $id, 'name' => $name],
                    'status' => $status?->value,
                    'plan' => $plan?->key,
                    'interval' => $s?->interval,
                    'access' => $restriction === null ? 'full' : 'limited',
                    'period' => $s !== null ? ['start' => CarbonImmutable::parse((string) $s->period_start)->toIso8601String(), 'end' => CarbonImmutable::parse((string) $s->period_end)->toIso8601String()] : null,
                    'usage' => $s !== null ? ['used' => (int) $s->used, 'included' => $status === SubscriptionStatus::Trialing ? (int) $s->trial_included_orders : (int) $plan?->includedOrders] : null,
                    'amount_due' => $due[$id][$currency] ?? 0,
                    'currency' => $currency,
                    'amounts_due' => (object) ($due[$id] ?? []),
                ];
            }

            return $out;
        });
    }

    /** @return list<array<string, mixed>> the newest invoices of every workspace, each with its workspace */
    public function invoices(string $organizationId, ?string $before, int $limit): array
    {
        $names = $this->workspaces($organizationId);
        if ($names === []) {
            return [];
        }

        return $this->tenant->runReadOnly(array_keys($names), fn (): array => array_values(Invoice::query()
            ->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit($limit)->get()
            ->map(fn (Invoice $i): array => [...$this->invoices->present($i), 'workspace' => ['id' => $i->workspace_id, 'name' => $names[$i->workspace_id] ?? null]])
            ->all()));
    }

    public function invoice(string $organizationId, string $invoiceId): ?Invoice
    {
        $names = $this->workspaces($organizationId);

        return $names === [] ? null : $this->tenant->runReadOnly(array_keys($names), fn (): ?Invoice => Invoice::query()->find($invoiceId));
    }
}
