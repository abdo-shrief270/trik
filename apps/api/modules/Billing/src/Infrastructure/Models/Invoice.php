<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\InvoiceKind;
use Modules\Billing\Domain\InvoiceStatus;

/**
 * An issued invoice. Lines: type (plan, overage, proration, discount), description, quantity, unit_amount, amount.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $number
 * @property InvoiceKind $kind
 * @property InvoiceStatus $status
 * @property string $currency
 * @property string $plan
 * @property Interval $interval
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property list<array{type: string, description: string, quantity: int, unit_amount: int, amount: int}> $lines
 * @property int $subtotal
 * @property int $discount
 * @property int $tax_rate_basis_points
 * @property int $tax
 * @property int $total
 * @property int $credit_applied
 * @property int $amount_due
 * @property array<string, string|null>|null $billing_contact
 * @property string $idempotency_key
 * @property Carbon $issued_at
 * @property Carbon $due_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $voided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Invoice extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'billing_invoices';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => InvoiceKind::class,
            'status' => InvoiceStatus::class,
            'interval' => Interval::class,
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'lines' => 'array',
            'subtotal' => 'integer',
            'discount' => 'integer',
            'tax_rate_basis_points' => 'integer',
            'tax' => 'integer',
            'total' => 'integer',
            'credit_applied' => 'integer',
            'amount_due' => 'integer',
            'billing_contact' => 'array',
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }
}
