<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The credit ledger: positive rows are credits staff granted, negative rows what invoices used.
 *
 * @property string $id
 * @property string $workspace_id
 * @property int $amount
 * @property string $reason
 * @property string $currency credit is spent only on invoices in its currency (#147)
 * @property string|null $invoice_id
 * @property string|null $created_by
 * @property Carbon|null $created_at
 */
final class Credit extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'billing_credits';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}
