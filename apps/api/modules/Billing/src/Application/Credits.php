<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Tenancy\TenantContext;
use Modules\Billing\Infrastructure\Models\Credit;

/** The workspace's credit (piastres): granted by staff in Trik HQ, used by the next invoices before any charge. */
final class Credits
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function balance(): int
    {
        return max(0, (int) Credit::query()->sum('amount'));
    }

    public function grant(int $amount, string $reason, ?string $staffId, ?string $invoiceId = null): Credit
    {
        $this->tenant->require();

        return Credit::query()->create(['amount' => $amount, 'reason' => mb_substr($reason, 0, 500), 'created_by' => $staffId, 'invoice_id' => $invoiceId]);
    }

    /** Uses up to $amount of the balance for an invoice; returns what was used. Call inside the invoice's transaction. */
    public function apply(int $amount, string $invoiceId, string $invoiceNumber): int
    {
        $used = min($amount, $this->balance());
        if ($used > 0) {
            Credit::query()->create(['amount' => -$used, 'reason' => "Applied to invoice {$invoiceNumber}", 'invoice_id' => $invoiceId]);
        }

        return $used;
    }

    /** @return list<array{id: string, amount: int, reason: string, invoice_id: string|null, created_by: string|null, created_at: string|null}> */
    public function history(int $limit = 50): array
    {
        return array_values(Credit::query()->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()->map(fn (Credit $c): array => [
            'id' => $c->id, 'amount' => $c->amount, 'reason' => $c->reason, 'invoice_id' => $c->invoice_id,
            'created_by' => $c->created_by, 'created_at' => $c->created_at?->toIso8601String(),
        ])->all());
    }
}
