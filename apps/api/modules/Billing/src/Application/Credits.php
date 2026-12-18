<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Tenancy\TenantContext;
use Modules\Billing\Infrastructure\Models\Credit;

/**
 * The workspace's credit (minor units of its currency): granted by staff in Trik HQ, used by the next invoices before
 * any charge. Each entry has a currency (#147): credit is only spent on invoices in that currency, so a workspace whose
 * billing currency changes keeps its old credit for invoices in the old one (and HQ sees both balances).
 */
final class Credits
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function balance(string $currency): int
    {
        return max(0, (int) Credit::query()->where('currency', $currency)->sum('amount'));
    }

    /** @return array<string, int> every currency with a balance above zero */
    public function balances(): array
    {
        $out = [];
        foreach (Credit::query()->groupBy('currency')->selectRaw('currency, sum(amount) as total')->orderBy('currency')->get() as $row) {
            $total = (int) $row->getAttribute('total');
            if ($total > 0) {
                $out[(string) $row->getAttribute('currency')] = $total;
            }
        }

        return $out;
    }

    public function grant(int $amount, string $currency, string $reason, ?string $staffId, ?string $invoiceId = null): Credit
    {
        $this->tenant->require();

        return Credit::query()->create(['amount' => $amount, 'currency' => $currency, 'reason' => mb_substr($reason, 0, 500), 'created_by' => $staffId, 'invoice_id' => $invoiceId]);
    }

    /**
     * Uses up to $amount of the balance in $currency for an invoice; returns what was used. Call inside the invoice's
     * transaction.
     */
    public function apply(int $amount, string $currency, string $invoiceId, string $invoiceNumber): int
    {
        $used = min($amount, $this->balance($currency));
        if ($used > 0) {
            Credit::query()->create(['amount' => -$used, 'currency' => $currency, 'reason' => "Applied to invoice {$invoiceNumber}", 'invoice_id' => $invoiceId]);
        }

        return $used;
    }

    /** @return list<array{id: string, amount: int, currency: string, reason: string, invoice_id: string|null, created_by: string|null, created_at: string|null}> */
    public function history(int $limit = 50): array
    {
        return array_values(Credit::query()->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()->map(fn (Credit $c): array => [
            'id' => $c->id, 'amount' => $c->amount, 'currency' => $c->currency, 'reason' => $c->reason, 'invoice_id' => $c->invoice_id,
            'created_by' => $c->created_by, 'created_at' => $c->created_at?->toIso8601String(),
        ])->all());
    }
}
